<details class="ud-game-group" wire:ignore.self>
    <summary><h3>{{ __('drivers.cap_heroes') }}</h3></summary>
    @if(isset($config['features']['heroes']))
        @php($hero = $config['features']['heroes'])
        @if(isset($config['relations'][$hero['relation']]))
            @include('livewire.admin.partials.game-data-row', ['purpose' => __('drivers.field_id_game'), 'tablePath' => 'draft.config.relations.'.$hero['relation'].'.table', 'columnPath' => 'draft.config.relations.'.$hero['relation'].'.foreign_column'])
            <label>{{ __('drivers.link_from', ['table' => $config['characters']['table']]) }}<input type="text" wire:model="draft.config.relations.{{ $hero['relation'] }}.local_column" maxlength="64"></label>
            @foreach(['count_column' => 'hero_count_label', 'played_column' => 'hero_played_label', 'claimed_column' => 'hero_claimed_label'] as $key => $label)
                @include('livewire.admin.partials.game-data-row', ['purpose' => __("drivers.{$label}"), 'tablePath' => 'draft.config.relations.'.$hero['relation'].'.table', 'columnPath' => 'draft.config.features.heroes.'.$key])
            @endforeach
            <details class="ud-field-source" wire:ignore.self><summary>{{ __('drivers.hero_filters') }}</summary><p class="ud-info">{{ __('drivers.hero_filters_help') }}</p><div class="ud-grid">
                @foreach(['played_column','played_value','active_column','active_value'] as $key)<label>{{ __("drivers.{$key}") }}<input type="text" wire:model="draft.config.features.heroes.{{ $key }}"></label>@endforeach
            </div></details>
        @else
            <p class="ud-field-error">{{ __('drivers.game_relation_missing') }}</p>
        @endif
        <div class="ud-actions"><button type="button" class="button button-secondary" wire:click="removeFeature('heroes')">{{ __('drivers.do_not_use') }}</button></div>
    @else
        <p class="ud-info">{{ __('drivers.heroes_setup_help') }}</p><div class="ud-actions"><button type="button" class="button button-secondary" wire:click="configureGameFeature('heroes')">{{ __('drivers.configure') }}</button></div>
    @endif
</details>

<details class="ud-game-group" wire:ignore.self>
    <summary><h3>{{ __('drivers.cap_castles') }}</h3></summary>
    @if(isset($config['features']['castles']))
        @php($castle = $config['features']['castles'])
        @php($details = $castle['clan_details'] ?? null)
        @php($nameRelation = $details['relation'] ?? $castle['clan_relation'])
        <div class="ud-grid">
            <label>{{ __('drivers.name_source') }}<select wire:model.live="draft.config.features.castles.name_source"><option value="catalog">{{ __('drivers.name_catalog') }}</option><option value="column">{{ __('drivers.name_column') }}</option></select>
                <small>{{ __('drivers.castle_name_help') }}</small>
            </label>
        </div>
        @if(isset($config['relations'][$castle['relation']], $config['relations'][$castle['clan_relation']], $config['relations'][$castle['leader_relation']], $config['relations'][$nameRelation]))
            @include('livewire.admin.partials.game-data-row', ['purpose' => __('drivers.castle_id'), 'tablePath' => 'draft.config.relations.'.$castle['relation'].'.table', 'columnPath' => 'draft.config.relations.'.$castle['relation'].'.foreign_column'])
            @if($castle['name_source'] === 'column')
                @include('livewire.admin.partials.game-data-row', ['purpose' => __('drivers.name_column'), 'tablePath' => 'draft.config.relations.'.$castle['relation'].'.table', 'columnPath' => 'draft.config.features.castles.name_column'])
            @endif
            @foreach(['id','level','reputation'] as $field)
                @include('livewire.admin.partials.game-data-row', ['purpose' => __("drivers.clan_{$field}"), 'tablePath' => 'draft.config.relations.'.$castle['clan_relation'].'.table', 'columnPath' => 'draft.config.features.castles.clan_columns.'.$field])
            @endforeach
            @include('livewire.admin.partials.game-data-row', ['purpose' => __('drivers.clan_name'), 'tablePath' => 'draft.config.relations.'.$nameRelation.'.table', 'columnPath' => 'draft.config.features.castles.clan_columns.name'])
            <div class="ud-actions">
                @if($details !== null)
                    <button type="button" class="button button-secondary" wire:click="configureCastleDetails(false)">{{ __('drivers.clan_details_same_table') }}</button>
                @else
                    <button type="button" class="button button-secondary" wire:click="configureCastleDetails(true)">{{ __('drivers.clan_details_source') }}</button>
                @endif
            </div>
            @if($details !== null)
                <div class="ud-grid">
                    <label>{{ __('drivers.link_from', ['table' => $config['relations'][$castle['clan_relation']]['table']]) }}<input type="text" wire:model="draft.config.relations.{{ $nameRelation }}.local_column" maxlength="64"></label>
                    <label>{{ __('drivers.link_to_table', ['table' => $config['relations'][$nameRelation]['table']]) }}<input type="text" wire:model="draft.config.relations.{{ $nameRelation }}.foreign_column" maxlength="64"></label>
                    <label>{{ __('drivers.clan_details_key_column') }}<input type="text" wire:model="draft.config.features.castles.clan_details.key_column" maxlength="64"></label>
                    <label>{{ __('drivers.clan_details_key_value') }}<input type="text" wire:model="draft.config.features.castles.clan_details.key_value"></label>
                </div>
            @endif
            @include('livewire.admin.partials.game-data-row', ['purpose' => __('drivers.leader_name_column'), 'tablePath' => 'draft.config.relations.'.$castle['leader_relation'].'.table', 'columnPath' => 'draft.config.features.castles.leader_name_column'])
            <details class="ud-field-source" wire:ignore.self>
                <summary>{{ __('drivers.relations') }}</summary>
                <div class="ud-grid">
                    <label>{{ __('drivers.link_from', ['table' => $config['relations'][$castle['clan_relation']]['table']]) }} ({{ __('drivers.cap_castles') }})<input type="text" wire:model="draft.config.relations.{{ $castle['relation'] }}.local_column" maxlength="64"></label>
                    <label>{{ __('drivers.link_from', ['table' => $config['relations'][$nameRelation]['table']]) }} ({{ __('drivers.leader_relation') }})<input type="text" wire:model="draft.config.relations.{{ $castle['leader_relation'] }}.local_column" maxlength="64"></label>
                    <label>{{ __('drivers.link_to_table', ['table' => $config['relations'][$castle['leader_relation']]['table']]) }}<input type="text" wire:model="draft.config.relations.{{ $castle['leader_relation'] }}.foreign_column" maxlength="64"></label>
                </div>
            </details>
        @else
            <p class="ud-field-error">{{ __('drivers.game_relation_missing') }}</p>
        @endif
        <div class="ud-actions"><button type="button" class="button button-secondary" wire:click="removeFeature('castles')">{{ __('drivers.do_not_use') }}</button></div>
    @else
        <p class="ud-info">{{ __('drivers.castles_setup_help') }}</p><div class="ud-actions"><button type="button" class="button button-secondary" wire:click="configureGameFeature('castles')">{{ __('drivers.configure') }}</button></div>
    @endif
</details>

<section class="ud-game-group">
    <h3>{{ __('drivers.rankings') }}</h3><p class="ud-info">{{ __('drivers.rankings_auto_help') }}</p>
    @foreach(['level' => 'level', 'pvp' => 'pvp_kills', 'pk' => 'pk_kills', 'play_time' => 'play_time_seconds'] as $name => $field)
        @php($mapping = $config['characters']['fields'][$field] ?? [])
        @if(in_array($mapping['kind'] ?? '', ['column', 'eav'], true) && !empty($mapping['column'] ?? $mapping['value_column'] ?? ''))
            @php($rankTable = $mapping['kind'] === 'eav' ? ($config['relations'][$mapping['relation']]['table'] ?? '') : $config['characters']['table'])
            @php($rankColumn = $mapping['column'] ?? $mapping['value_column'])
            <fieldset class="ud-ranking" wire:key="game-ranking-{{ $name }}">
                <legend>{{ __("drivers.cap_{$name}") }}</legend>
                <div class="ud-ranking-source">
                    <label>{{ __('drivers.table') }}<input type="text" value="{{ $rankTable }}" readonly data-ranking-table></label>
                    <span class="ud-arrow" aria-hidden="true">→</span>
                    <label>{{ __('drivers.primary_sort') }}<input type="text" value="{{ $rankColumn }}" readonly></label>
                    <span class="ud-arrow" aria-hidden="true">→</span>
                    <label>{{ __('drivers.secondary') }}<select wire:model="draft.config.rankings.{{ $name }}.secondary"><option value="">{{ __('drivers.no_secondary_sort') }}</option>@foreach($config['characters']['fields'] as $key => $def)@if(($def['kind'] ?? 'column') === 'column' && !empty($def['column']) && ($mapping['kind'] === 'eav' || $def['column'] !== $rankColumn))<option value="{{ $def['column'] }}">{{ __("drivers.field_{$key}") }} ({{ $config['characters']['table'] }} → {{ $def['column'] }})</option>@endif @endforeach</select></label>
                </div>
                <p class="ud-info">{{ __("drivers.ranking_{$name}_help") }}</p>
                <label class="ud-check"><input type="checkbox" wire:model="draft.config.rankings.{{ $name }}.positive_only">{{ __('drivers.positive_only') }}</label>
            </fieldset>
        @endif
    @endforeach
</section>

<section class="ud-game-group">
    <div class="ud-section-head"><div><h3>{{ __('drivers.filters') }}</h3><p>{{ __('drivers.filters_help', ['table' => $config['characters']['table']]) }}</p></div><button type="button" class="button button-secondary" wire:click="addFilter">+ {{ __('drivers.add_row') }}</button></div>
    <p class="ud-info">{{ __('drivers.filter_examples') }}</p>
    <p class="ud-info">{{ __('drivers.filter_scope_help') }}</p>
    @foreach($config['filters'] as $index => $filter)
        <div class="ud-filter" wire:key="game-filter-{{ $index }}">
        <div class="ud-filter-row">
            <label>{{ __('drivers.table') }}<input type="text" wire:model.live.blur="draft.config.filters.{{ $index }}.table" maxlength="64" data-filter-table></label>
            <span class="ud-arrow" aria-hidden="true">→</span>
            <label>{{ __('drivers.column') }}<input type="text" wire:model="draft.config.filters.{{ $index }}.column" maxlength="64"></label>
            <span class="ud-arrow" aria-hidden="true">→</span>
            <label>{{ __('drivers.condition') }}<select wire:model.live="draft.config.filters.{{ $index }}.op"><option value="eq">{{ __('drivers.equals') }}</option><option value="gt">{{ __('drivers.greater_than') }}</option><option value="zero_or_null">{{ __('drivers.zero_or_empty') }}</option></select></label>
            <span class="ud-arrow" aria-hidden="true">→</span>
            @if($filter['op'] !== 'zero_or_null')<label>{{ __('drivers.value') }}<input type="text" wire:model="draft.config.filters.{{ $index }}.value"></label>@else<label>{{ __('drivers.value') }}<input type="text" value="{{ __('drivers.filter_value_not_needed') }}" readonly></label>@endif
            <button type="button" class="button button-secondary" wire:click="removeFilter({{ $index }})">{{ __('drivers.remove') }}</button>
        </div>
        @if(($filter['table'] ?? $config['characters']['table']) !== $config['characters']['table'])
            <div class="ud-filter-link">
                <p class="ud-info">{{ __('drivers.filter_link_help') }}</p>
                <div class="ud-filter-link-fields">
                    <label>{{ __('drivers.filter_local_key', ['table' => $config['characters']['table']]) }}<input type="text" wire:model="draft.config.filters.{{ $index }}.link.local_column" maxlength="64"></label>
                    <span class="ud-arrow" aria-hidden="true">↔</span>
                    <label>{{ __('drivers.filter_foreign_key', ['table' => $filter['table']]) }}<input type="text" wire:model="draft.config.filters.{{ $index }}.link.foreign_column" maxlength="64"></label>
                </div>
            </div>
        @endif
        </div>
    @endforeach
</section>

@include('livewire.admin.partials.driver-extensions')
