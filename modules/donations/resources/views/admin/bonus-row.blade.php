<div class="settings-grid" data-donation-bonus-row>
    <x-admin.field :for="'bonus-currency-'.$index" :name="'rules.'.$index.'.currency'" :label="__('module-donations::messages.currency')">
        <select id="bonus-currency-{{ $index }}" name="rules[{{ $index }}][currency]" required @disabled($readOnly)>
            <option value="">{{ __('module-donations::messages.choose_currency') }}</option>
            @foreach($currencies as $currency)
                <option value="{{ $currency['code'] }}" @selected(($row['currency'] ?? '') === $currency['code'])>{{ $currency['code'] }} · {{ $currency['name'] }}</option>
            @endforeach
        </select>
    </x-admin.field>
    <x-admin.field :for="'bonus-threshold-'.$index" :name="'rules.'.$index.'.threshold'" :label="__('module-donations::messages.bonus_threshold')">
        <input id="bonus-threshold-{{ $index }}" name="rules[{{ $index }}][threshold]" type="text" inputmode="decimal" maxlength="20" required value="{{ is_scalar($row['threshold'] ?? null) ? $row['threshold'] : '' }}" @disabled($readOnly)>
    </x-admin.field>
    <x-admin.field :for="'bonus-percent-'.$index" :name="'rules.'.$index.'.percent'" :label="__('module-donations::messages.bonus_percent')">
        <input id="bonus-percent-{{ $index }}" name="rules[{{ $index }}][percent]" type="number" min="1" max="{{ $maxPercent }}" step="1" required value="{{ is_scalar($row['percent'] ?? null) ? $row['percent'] : '' }}" @disabled($readOnly)>
    </x-admin.field>
    @unless($readOnly)
        <div class="admin-field">
            <x-admin.button type="button" data-donation-bonus-remove>{{ __('module-donations::messages.bonus_remove') }}</x-admin.button>
        </div>
    @endunless
    @error('rules.'.$index)<p class="admin-field-error" role="alert">{{ $message }}</p>@enderror
</div>
