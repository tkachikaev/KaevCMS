<?php

namespace App\Services\GameWorld;

use App\Support\UniversalDrivers\CastleNameCatalog;
use App\Support\UniversalDrivers\CharacterRescueMapping;
use App\Support\UniversalDrivers\GameCharacterFilters;
use App\Support\UniversalDrivers\ProfileSchema;
use App\Support\UniversalDrivers\ProfileValidationException;
use App\Support\UniversalDrivers\ProfileValidator;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;

/**
 * Read-only ranking/hero/castle adapter. SQL identifiers are validated JSON DATA;
 * query values are parameter-bound through Laravel's query builder.
 */
final class UniversalGameWorldReader
{
    private const RANKING_FIELDS = ['level' => 'level', 'pvp' => 'pvp_kills', 'pk' => 'pk_kills', 'play_time' => 'play_time_seconds'];

    public function __construct(
        private readonly ProfileValidator $validator = new ProfileValidator,
        private readonly CastleNameCatalog $castleNames = new CastleNameCatalog,
    ) {}

    /** @param array<string,mixed> $profile
     * @return array{missing_required:list<string>,missing_optional:list<string>}
     */
    public function diagnose(Connection $database, array $profile): array
    {
        $config = $this->configuration($database, $profile);
        $report = ProfileSchema::inspect($database, $config['requirements']);

        return ['missing_required' => $report['missing_required'], 'missing_optional' => $report['missing_optional']];
    }

    /** @param array<string,mixed> $profile */
    public function countCharacters(Connection $database, array $profile): int
    {
        $config = $this->configuration($database, $profile, 'characters');
        $base = $config['characters']['table'];
        $schema = $database->getSchemaBuilder();
        if (! $schema->hasTable($base)) {
            throw new ProfileValidationException('The character table is unavailable.');
        }
        $columns = [];
        foreach (array_keys(GameCharacterFilters::requirements($config)) as $table) {
            $columns[$table] = $schema->hasTable($table) ? $schema->getColumnListing($table) : [];
        }
        $query = $database->table($base);
        GameCharacterFilters::apply($query, $config, $columns, $base);

        return (int) $query->count();
    }

    /** @param array<string,mixed> $profile
     * @return list<string>
     */
    public function capabilities(Connection $database, array $profile): array
    {
        $config = $this->configuration($database, $profile);
        $schema = ProfileSchema::inspect($database, $config['requirements']);
        $this->requireCore($schema);
        $supported = [];
        foreach (array_keys(self::RANKING_FIELDS) as $section) {
            if (in_array($section, $config['capabilities'], true)
                && $this->rankingColumn($database, $config, $schema['columns'], $section) !== null) {
                $supported[] = $section;
            }
        }
        foreach (['heroes', 'castles'] as $feature) {
            if (in_array($feature, $config['capabilities'], true) && $this->featureIsAvailable($database, $config, $schema['columns'], $feature)) {
                $supported[] = $feature;
            }
        }
        $rescue = CharacterRescueMapping::fromProfile($profile);
        if ($rescue !== null && $rescue->capabilities($database)->supported) {
            $supported[] = 'character_rescue';
        }

        return $supported;
    }

    /** @param array<string,mixed> $profile
     * @return list<array<string,mixed>>
     */
    public function ranking(Connection $database, array $profile, string $section, int $limit, ?string $chronicle = null): array
    {
        if (! isset(self::RANKING_FIELDS[$section])) {
            throw new InvalidArgumentException('Unsupported character ranking section.');
        }
        $config = $this->configuration($database, $profile, $section);
        $schema = ProfileSchema::inspect($database, $config['requirements']);
        $this->requireCore($schema);
        $rankColumn = $this->rankingColumn($database, $config, $schema['columns'], $section);
        if ($rankColumn === null) {
            throw new ProfileValidationException('Ranking source is unavailable.');
        }
        $query = $this->characterQuery($database, $config, $schema['columns'], $chronicle);
        $rank = $config['rankings'][$section];
        $secondary = $rank['secondary'];
        if ($rank['positive_only']) {
            $query->where($rankColumn, '>', 0);
        }
        $query->orderByDesc($rankColumn);
        if ($secondary !== null) {
            $query->orderByDesc('c.'.$secondary);
        }
        $query->orderBy('c.'.$config['characters']['fields']['name']['column']);
        $rows = $this->rows($query->limit(min(max($limit, 1), 100))->get());

        return $this->hydrateHero($database, $config, $schema['columns'], $rows);
    }

    /** @param array<string,mixed> $profile
     * @return list<array<string,mixed>>
     */
    public function heroes(Connection $database, array $profile, ?string $chronicle = null): array
    {
        $config = $this->configuration($database, $profile, 'heroes');
        $schema = ProfileSchema::inspect($database, $config['requirements']);
        $this->requireCore($schema);
        if (! $this->featureIsAvailable($database, $config, $schema['columns'], 'heroes')) {
            return [];
        }
        $feature = $config['features']['heroes'];
        $relation = $config['relations'][$feature['relation']];
        $levelColumn = $this->mappedMetricColumn($database, $config, $schema['columns'], 'level');
        if ($levelColumn === null) {
            return [];
        }
        $query = $this->characterQuery($database, $config, $schema['columns'], $chronicle);
        $query->join($relation['table'].' as hero_record', 'hero_record.'.$relation['foreign_column'], '=', 'c.'.$relation['local_column']);
        if (array_key_exists('played_value', $feature)) {
            $query->where('hero_record.'.($feature['played_column'] ?? 'played'), $feature['played_value']);
        }
        if (array_key_exists('active_value', $feature)) {
            $query->where('hero_record.'.($feature['active_column'] ?? 'active'), $feature['active_value']);
        }
        $query->addSelect([
            'hero_record.'.($feature['count_column'] ?? 'count').' as hero_count',
            'hero_record.'.($feature['played_column'] ?? 'played').' as hero_played',
            'hero_record.'.($feature['claimed_column'] ?? ($feature['active_column'] ?? 'claimed')).' as hero_claimed',
        ])->orderByDesc($levelColumn)
            ->orderBy('c.'.$config['characters']['fields']['name']['column']);

        return $this->hydrateHero($database, $config, $schema['columns'], $this->rows($query->get()));
    }

    /** @param array<string,mixed> $profile
     * @return list<array<string,mixed>>
     */
    public function castleOwners(Connection $database, array $profile): array
    {
        $config = $this->configuration($database, $profile, 'castles');
        $schema = ProfileSchema::inspect($database, $config['requirements']);
        $this->requireCore($schema);
        if (! $this->featureIsAvailable($database, $config, $schema['columns'], 'castles')) {
            return [];
        }
        $feature = $config['features']['castles'];
        $castle = $config['relations'][$feature['relation']];
        $clan = $config['relations'][$feature['clan_relation'] ?? 'clan'];
        $leader = $config['relations'][$feature['leader_relation'] ?? 'leader'];
        $clanColumns = $feature['clan_columns'] ?? [
            'id' => 'clan_id', 'name' => 'clan_name', 'level' => 'clan_level', 'reputation' => 'reputation_score',
        ];
        $leaderName = $feature['leader_name_column'] ?? 'char_name';
        // A clan may store its name and leader in a keyed detail record.
        // The optional mapping remains declarative and never supplies SQL.
        $query = $database->table($clan['table'].' as clan')
            ->join($castle['table'].' as castle', 'castle.'.$castle['foreign_column'], '=', 'clan.'.$castle['local_column']);
        $clanName = 'clan.'.$clanColumns['name'];
        $leaderKey = 'clan.'.$leader['local_column'];
        if (isset($feature['clan_details'])) {
            $details = $feature['clan_details'];
            $relation = $config['relations'][$details['relation']];
            $grammar = $database->getQueryGrammar();
            $main = $database->table($relation['table'])
                ->select($relation['foreign_column'].' as ud_clan_id')
                ->where($details['key_column'], $details['key_value'])
                ->groupBy($relation['foreign_column'])
                ->havingRaw('COUNT(*) = 1')
                ->selectRaw('MAX('.$grammar->wrap($clanColumns['name']).') as ud_clan_name')
                ->selectRaw('MAX('.$grammar->wrap($leader['local_column']).') as ud_leader_id');
            $query->joinSub($main, 'ud_clan_details', 'ud_clan_details.ud_clan_id', '=', 'clan.'.$relation['local_column']);
            $clanName = 'ud_clan_details.ud_clan_name';
            $leaderKey = 'ud_clan_details.ud_leader_id';
        }
        $query->leftJoin($leader['table'].' as leader', 'leader.'.$leader['foreign_column'], '=', $leaderKey)
            ->where('clan.'.$castle['local_column'], '>', 0)
            ->select([
                'castle.'.$castle['foreign_column'].' as castle_id',
                'clan.'.$clanColumns['id'].' as clan_id',
                $clanName.' as clan_name',
                'clan.'.$clanColumns['level'].' as clan_level',
                'clan.'.$clanColumns['reputation'].' as reputation_score',
                'leader.'.$leaderName.' as leader_name',
            ])->orderBy('castle.'.$castle['foreign_column']);
        if ($feature['name_source'] === 'column') {
            $query->addSelect('castle.'.$feature['name_column'].' as castle_name');
        }
        $rows = $this->rows($query->get(), 'castle_id');
        if ($feature['name_source'] === 'catalog') {
            foreach ($rows as &$row) {
                $row['castle_name'] = $this->castleNames->name((int) $row['castle_id']);
            }
            unset($row);
        }

        return $rows;
    }

    /** @param array<string,mixed> $profile
     * @return array<string,mixed>
     */
    private function configuration(Connection $database, array $profile, ?string $capability = null): array
    {
        $this->validator->validate($profile);
        // Read-only query builders also support local SQLite fixtures; the external gateway uses MySQL.
        if ($profile['type'] !== 'game' || $profile['config']['database']['dialect'] !== 'mysql' || ! in_array($database->getDriverName(), ['mysql', 'sqlite'], true)) {
            throw new ProfileValidationException('The selected profile requires a MySQL GameServer connection.');
        }
        if ($capability !== null && ! in_array($capability, $profile['config']['capabilities'], true)) {
            throw new ProfileValidationException('The game profile does not support the requested operation.');
        }

        return $profile['config'];
    }

    /** @param array{missing_required:list<string>} $schema */
    private function requireCore(array $schema): void
    {
        if ($schema['missing_required'] !== []) {
            throw new ProfileValidationException('Required GameServer schema is unavailable: '.implode(', ', $schema['missing_required']));
        }
    }

    /** @param array<string,mixed> $config
     * @param  array<string,list<string>>  $columns
     */
    private function featureIsAvailable(Connection $database, array $config, array $columns, string $featureName): bool
    {
        $feature = $config['features'][$featureName] ?? null;
        if ($feature === null) {
            return false;
        }
        $relation = $config['relations'][$feature['relation']];
        $available = $columns[$relation['table']] ?? [];
        if ($available === []) {
            return false;
        }
        $needed = $featureName === 'heroes'
            ? [$relation['foreign_column'], $feature['count_column'] ?? 'count', $feature['played_column'] ?? 'played', $feature['claimed_column'] ?? ($feature['active_column'] ?? 'claimed')]
            : [$relation['foreign_column'], ...($feature['name_source'] === 'column' ? [$feature['name_column']] : [])];
        if ($featureName === 'heroes') {
            if (
                $this->mappedMetricColumn($database, $config, $columns, 'level') === null
                || ! ProfileSchema::hasAll($columns[$config['characters']['table']] ?? [], [$relation['local_column']])
            ) {
                return false;
            }
            if (isset($feature['active_column']) || array_key_exists('active_value', $feature)) {
                $needed[] = $feature['active_column'] ?? 'active';
            }
        } else {
            $clan = $config['relations'][$feature['clan_relation'] ?? 'clan'] ?? null;
            $leader = $config['relations'][$feature['leader_relation'] ?? 'leader'] ?? null;
            if ($clan === null || $leader === null || $clan['table'] === '') {
                return false;
            }
            $clanCols = $feature['clan_columns'] ?? [
                'id' => 'clan_id', 'name' => 'clan_name', 'level' => 'clan_level', 'reputation' => 'reputation_score',
            ];
            $clanNeeded = [$relation['local_column'], $clanCols['id'], $clanCols['level'], $clanCols['reputation']];
            if (isset($feature['clan_details'])) {
                $details = $feature['clan_details'];
                $detailRelation = $config['relations'][$details['relation']];
                $clanNeeded[] = $detailRelation['local_column'];
                if (! ProfileSchema::hasAll($columns[$detailRelation['table']] ?? [], [
                    $detailRelation['foreign_column'],
                    $details['key_column'],
                    $clanCols['name'],
                    $leader['local_column'],
                ])) {
                    return false;
                }
            } else {
                array_push($clanNeeded, $clanCols['name'], $leader['local_column']);
            }
            if (! ProfileSchema::hasAll($columns[$clan['table']] ?? [], $clanNeeded)) {
                return false;
            }
            if (! ProfileSchema::hasAll($columns[$leader['table']] ?? [], [$leader['foreign_column'], $feature['leader_name_column'] ?? 'char_name'])) {
                return false;
            }
        }

        return ProfileSchema::hasAll($available, $needed);
    }

    /** Resolve the configured rank source using the same schema and aliases as the world query.
     * @param  array<string,mixed>  $config
     * @param  array<string,list<string>>  $columns
     */
    private function rankingColumn(Connection $database, array $config, array $columns, string $section): ?string
    {
        $rank = $config['rankings'][$section] ?? null;
        if ($rank === null) {
            return null;
        }
        $table = $config['characters']['table'];
        $baseColumns = $columns[$table] ?? [];
        if ($rank['secondary'] !== null
            && (! ProfileSchema::hasAll($baseColumns, [$rank['secondary']])
                || ! ProfileSchema::integerColumn($database, $table, $rank['secondary']))) {
            return null;
        }
        $name = self::RANKING_FIELDS[$section];
        $field = $config['characters']['fields'][$name] ?? [];
        if (($field['kind'] ?? null) === 'eav') {
            if ($rank['column'] !== $field['value_column']) {
                return null;
            }

            return $this->mappedMetricColumn($database, $config, $columns, $name);
        }

        return ProfileSchema::hasAll($baseColumns, [$rank['column']])
            && ProfileSchema::integerColumn($database, $table, $rank['column'])
            ? 'c.'.$rank['column']
            : null;
    }

    /** @param array<string,mixed> $config
     * @param  array<string,list<string>>  $columns
     */
    private function mappedMetricColumn(Connection $database, array $config, array $columns, string $name): ?string
    {
        $field = $config['characters']['fields'][$name] ?? [];
        if (($field['kind'] ?? null) === 'column') {
            $table = $config['characters']['table'];

            return ProfileSchema::hasAll($columns[$table] ?? [], [$field['column']])
                && ProfileSchema::integerColumn($database, $table, $field['column'])
                ? 'c.'.$field['column']
                : null;
        }
        if (($field['kind'] ?? null) === 'eav') {
            foreach ($this->eavGroups($config, $columns) as $group) {
                if (isset($group['fields'][$name])) {
                    // A text column would rank 9 above 80. Do not silently sort lexically.
                    return ProfileSchema::integerColumn($database, $group['relation']['table'], $field['value_column'])
                        ? $group['alias'].'.'.$name
                        : null;
                }
            }
        }

        return null;
    }

    /**
     * Fields sharing a table/link/key are projected from the same matching row.
     * No arbitrary SQL is accepted from a profile.
     *
     * @param  array<string,mixed>  $config
     * @param  array<string,list<string>>  $columns
     * @return list<array{alias:string,relation:array<string,mixed>,key_column:string,key_value:mixed,fields:array<string,string>}>
     */
    private function eavGroups(array $config, array $columns): array
    {
        $groups = [];
        $baseColumns = $columns[$config['characters']['table']] ?? [];
        foreach ($config['characters']['fields'] as $name => $field) {
            if ($field['kind'] !== 'eav') {
                continue;
            }
            $relation = $config['relations'][$field['relation']];
            if (
                ! ProfileSchema::hasAll($baseColumns, [$relation['local_column']])
                || ! ProfileSchema::hasAll($columns[$relation['table']] ?? [], [$relation['foreign_column'], $field['key_column'], $field['value_column']])
            ) {
                continue;
            }
            $key = json_encode([$field['relation'], $field['key_column'], $field['key_value']], JSON_THROW_ON_ERROR);
            $groups[$key] ??= [
                'alias' => 'ud_eav_'.count($groups),
                'relation' => $relation,
                'key_column' => $field['key_column'],
                'key_value' => $field['key_value'],
                'fields' => [],
            ];
            $groups[$key]['fields'][$name] = $field['value_column'];
        }

        return array_values($groups);
    }

    /** @param array<string,mixed> $config
     * @param  array<string,list<string>>  $columns
     */
    private function characterQuery(Connection $database, array $config, array $columns, ?string $chronicle): Builder
    {
        $characters = $config['characters'];
        $table = $characters['table'];
        $fields = $characters['fields'];
        $mainColumns = $columns[$table] ?? [];
        $query = $database->table($table.' as c');
        GameCharacterFilters::apply($query, $config, $columns, 'c');
        $relationNames = [];
        foreach ($fields as $field) {
            if ($field['kind'] === 'related') {
                $relationNames[$field['relation']] = true;
            }
        }
        $joined = [];
        foreach (array_keys($relationNames) as $name) {
            $relation = $config['relations'][$name];
            if ($relation['cardinality'] !== 'one') {
                throw new ProfileValidationException('Character relation must be single-row for world views.');
            }
            if (! array_key_exists($relation['table'], $columns)) {
                throw new ProfileValidationException('Mapped relation must declare its table in schema requirements: '.$relation['table']);
            }
            if (
                ! ProfileSchema::hasAll($mainColumns, [$relation['local_column']])
                || ! ProfileSchema::hasAll($columns[$relation['table']], [$relation['foreign_column']])
            ) {
                continue; // Missing optional data source; retain the character.
            }
            $query->leftJoin($relation['table'].' as r_'.$name, 'r_'.$name.'.'.$relation['foreign_column'], '=', 'c.'.$relation['local_column']);
            $joined[$name] = true;
        }
        $eavColumns = [];
        foreach ($this->eavGroups($config, $columns) as $group) {
            $relation = $group['relation'];
            $alias = $group['alias'];
            // A key must identify exactly one row. Ambiguous rows are not
            // ranked as a fabricated value or multiplied by a many-row join.
            $sub = $database->table($relation['table'])
                ->select($relation['foreign_column'].' as ud_owner_id')
                ->where($group['key_column'], $group['key_value'])
                ->groupBy($relation['foreign_column'])
                ->havingRaw('COUNT(*) = 1');
            $grammar = $database->getQueryGrammar();
            foreach ($group['fields'] as $name => $column) {
                $sub->selectRaw('MAX('.$grammar->wrap($column).') as '.$grammar->wrap($name));
                $eavColumns[$name] = $alias.'.'.$name;
            }
            if ($relation['join'] === 'inner') {
                $query->joinSub($sub, $alias, $alias.'.ud_owner_id', '=', 'c.'.$relation['local_column']);
            } else {
                $query->leftJoinSub($sub, $alias, $alias.'.ud_owner_id', '=', 'c.'.$relation['local_column']);
            }
        }
        foreach ($fields as $name => $field) {
            if ($field['kind'] === 'column' && ProfileSchema::hasAll($mainColumns, [$field['column']])) {
                $query->addSelect('c.'.$field['column'].' as '.$name);
            } elseif ($field['kind'] === 'choice') {
                $choice = ProfileSchema::chosenColumn($field, $mainColumns, $chronicle);
                if ($choice !== null) {
                    $query->addSelect('c.'.$choice.' as '.$name);
                }
            } elseif ($field['kind'] === 'related') {
                $relation = $config['relations'][$field['relation']];
                if (isset($joined[$field['relation']]) && ProfileSchema::hasAll($columns[$relation['table']], [$field['column']])) {
                    $query->addSelect('r_'.$field['relation'].'.'.$field['column'].' as '.$name);
                } else {
                    $query->selectRaw('NULL as '.$database->getQueryGrammar()->wrap($name));
                }
            } elseif ($field['kind'] === 'operator' && $field['operator'] === 'rusacis_hero_active') {
                $query->addSelect('c.'.$config['characters']['fields']['id']['column'].' as __hero_character_id');
                if (ProfileSchema::hasAll($mainColumns, ['herountil'])) {
                    $query->addSelect('c.herountil as __hero_until');
                }
            } elseif ($field['kind'] === 'eav') {
                if (isset($eavColumns[$name])) {
                    $query->addSelect($eavColumns[$name].' as '.$name);
                } else {
                    $query->selectRaw('NULL as '.$database->getQueryGrammar()->wrap($name));
                }
            }
        }

        return $query;
    }

    /** @param iterable<object> $records
     * @return list<array<string,mixed>>
     */
    private function rows(iterable $records, string $identity = 'id'): array
    {
        $result = [];
        $seen = [];
        foreach ($records as $record) {
            $row = (array) $record;
            $key = (string) ($row[$identity] ?? '');
            if ($key === '' || isset($seen[$key])) {
                throw new ProfileValidationException('Duplicate or missing identity in world result.');
            }
            $seen[$key] = true;
            $result[] = $row;
        }

        return $result;
    }

    /** @param array<string,mixed> $config
     * @param  array<string,list<string>>  $columns
     * @param  list<array<string,mixed>>  $rows
     * @return list<array<string,mixed>>
     */
    private function hydrateHero(Connection $database, array $config, array $columns, array $rows): array
    {
        $kind = $config['characters']['fields']['hero']['kind'] ?? null;
        $operator = $kind === 'operator';
        if (
            $rows === []
            || ($kind !== null && ! $operator)
            || ($kind === null && ! in_array('heroes', $config['capabilities'], true))
        ) {
            return $rows;
        }
        $feature = $config['features']['heroes'] ?? null;
        $heroIds = [];
        $relation = $feature === null ? null : $config['relations'][$feature['relation']];
        $playedColumn = $feature['played_column'] ?? 'played';
        $activeColumn = $feature['active_column'] ?? 'active';
        $played = $operator || ($feature !== null && array_key_exists('played_value', $feature));
        $active = $operator || ($feature !== null && array_key_exists('active_value', $feature));
        if (
            $relation !== null
            && $relation['local_column'] === $config['characters']['fields']['id']['column']
            && ProfileSchema::hasAll($columns[$relation['table']] ?? [], [
                $relation['foreign_column'],
                ...($played ? [$playedColumn] : []),
                ...($active ? [$activeColumn] : []),
            ])
        ) {
            $values = array_column($rows, $operator ? '__hero_character_id' : 'id');
            $query = $database->table($relation['table'])->whereIn($relation['foreign_column'], $values);
            if ($played) {
                $query->where($playedColumn, $feature['played_value'] ?? 1);
            }
            if ($active) {
                $query->where($activeColumn, $feature['active_value'] ?? 1);
            }
            foreach ($query->get([$relation['foreign_column']]) as $item) {
                $heroIds[(string) $item->{$relation['foreign_column']}] = true;
            }
        }
        $now = $operator ? now()->getTimestampMs() : 0;
        foreach ($rows as &$row) {
            $id = (string) ($row[$operator ? '__hero_character_id' : 'id'] ?? '');
            $row['hero'] = (int) (($operator && (int) ($row['__hero_until'] ?? 0) > $now) || isset($heroIds[$id]));
            unset($row['__hero_character_id'], $row['__hero_until']);
        }
        unset($row);

        return $rows;
    }
}
