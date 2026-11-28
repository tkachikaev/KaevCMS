<?php

namespace Tests\Unit\UniversalDrivers;

use App\Support\UniversalDrivers\BundledProfileCatalog;
use App\Support\UniversalDrivers\GameProfileEditor;
use App\Support\UniversalDrivers\ProfileValidator;
use PHPUnit\Framework\TestCase;

final class GameProfileEditorTest extends TestCase
{
    public function test_key_value_fields_keep_supported_rankings_and_hero_lists(): void
    {
        $profile = (new BundledProfileCatalog)->all()['game:rusacis'];
        $old = $profile['config'];
        $profile['config']['characters']['fields']['title'] = ['kind' => 'eav', 'relation' => 'stats', 'key_column' => 'param', 'value_column' => 'value', 'key_value' => 'title'];
        $profile['config']['relations']['stats'] = ['table' => 'character_stats', 'local_column' => 'obj_Id', 'foreign_column' => 'char_id', 'cardinality' => 'many', 'join' => 'left'];
        $result = (new GameProfileEditor)->prepare($profile, $old);
        (new ProfileValidator)->validate($result);
        $this->assertSame(['characters', 'level', 'pvp', 'pk', 'play_time', 'heroes', 'castles', 'character_rescue'], $result['config']['capabilities']);
        $this->assertSame(array_keys($profile['config']['rankings']), array_keys($result['config']['rankings']));
        $rules = array_column($result['config']['requirements'], null, 'table');
        $this->assertSame(['char_id', 'param', 'value'], $rules['character_stats']['columns']);
    }

    public function test_bundled_mappings_remain_valid_and_optional_world_tables_stay_optional(): void
    {
        foreach ((new BundledProfileCatalog)->all() as $profile) {
            if ($profile['type'] !== 'game') {
                continue;
            }
            $result = (new GameProfileEditor)->prepare($profile, $profile['config']);
            (new ProfileValidator)->validate($result);
            $this->assertSame($profile['config']['characters'], $result['config']['characters']);
            $this->assertSame($profile['config']['features'], $result['config']['features']);
            $rules = array_column($result['config']['requirements'], null, 'table');
            if ($profile['id'] === 'lucera2') {
                $this->assertSame(['characters', 'level', 'pvp', 'pk', 'play_time', 'heroes', 'castles'], $result['config']['capabilities']);
                $this->assertSame($profile['config']['rankings'], $result['config']['rankings']);
                $this->assertTrue($rules['character_subclasses']['required']);
                $this->assertEqualsCanonicalizing(['char_obj_id', 'active', 'level', 'exp', 'class_id'], $rules['character_subclasses']['columns']);
                foreach (['oly_heroes', 'castle', 'clan_data', 'clan_subpledges'] as $table) {
                    $this->assertFalse($rules[$table]['required']);
                }
                $this->assertContains('leader_id', $rules['clan_subpledges']['optional_columns']);
                $this->assertNotContains('clanid', $rules['characters']['columns']);

                continue;
            }
            $this->assertFalse($rules['heroes']['required']);
            $this->assertFalse($rules['castle']['required']);
            $this->assertContains('character_rescue', $result['config']['capabilities']);
            if ($profile['id'] === 'l2j_mobius') {
                $this->assertContains('createDate', $rules['characters']['optional_columns']);
                $this->assertContains('karma', $rules['characters']['any_columns']);
            }
        }
    }

    public function test_optional_features_do_not_make_coordinates_or_castle_only_columns_required(): void
    {
        $profile = (new BundledProfileCatalog)->all()['game:rusacis'];
        $original = $profile['config'];
        $profile['config']['characters']['fields']['x']['column'] = 'position_x';
        unset($original['characters']['fields']['x']);
        $result = (new GameProfileEditor)->prepare($profile, $original);
        (new ProfileValidator)->validate($result);
        $rules = array_column($result['config']['requirements'], null, 'table');

        $this->assertContains('position_x', $rules['characters']['optional_columns']);
        $this->assertNotContains('position_x', $rules['characters']['columns']);
        $this->assertContains('hasCastle', $rules['clan_data']['optional_columns']);
        $this->assertNotContains('hasCastle', $rules['clan_data']['columns']);
        $this->assertContains('clan_name', $rules['clan_data']['columns']);
        $this->assertContains('accesslevel', $rules['characters']['columns']);
        $this->assertContains('deletetime', $rules['characters']['columns']);
    }

    public function test_unsafe_coordinate_or_missing_guard_mapping_does_not_enable_rescue(): void
    {
        $profile = (new BundledProfileCatalog)->all()['game:rusacis'];
        $original = $profile['config'];

        $profile['config']['characters']['fields']['x']['column'] = 'accesslevel';
        $result = (new GameProfileEditor)->prepare($profile, $original);
        (new ProfileValidator)->validate($result);
        $this->assertNotContains('character_rescue', $result['config']['capabilities']);

        $profile['config'] = $original;
        unset($profile['config']['filters'][1]);
        $profile['config']['filters'] = array_values($profile['config']['filters']);
        $result = (new GameProfileEditor)->prepare($profile, $original);
        (new ProfileValidator)->validate($result);
        $this->assertNotContains('character_rescue', $result['config']['capabilities']);
    }

    public function test_renaming_character_table_and_fields_updates_checks_and_rankings(): void
    {
        $profile = (new BundledProfileCatalog)->all()['game:rusacis'];
        $old = $profile['config'];
        $profile['config']['characters']['table'] = 'players';
        $profile['config']['characters']['fields']['id']['column'] = 'player_id';
        $profile['config']['characters']['fields']['level']['column'] = 'player_level';
        $result = (new GameProfileEditor)->prepare($profile, $old);
        (new ProfileValidator)->validate($result);
        $rules = array_column($result['config']['requirements'], null, 'table');
        $this->assertArrayNotHasKey('characters', $rules);
        $this->assertContains('player_id', $rules['players']['columns']);
        $this->assertNotContains('obj_Id', $rules['players']['columns']);
        $this->assertSame('player_level', $result['config']['rankings']['level']['column']);
        $this->assertSame('player_level', $result['config']['rankings']['pvp']['secondary']);
        $this->assertSame('players', $result['config']['relations']['leader']['table']);
        $this->assertSame('player_id', $result['config']['relations']['heroes']['local_column']);
        $this->assertSame('player_id', $result['config']['relations']['leader']['foreign_column']);
    }
}
