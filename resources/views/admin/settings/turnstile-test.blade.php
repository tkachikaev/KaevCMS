@extends('admin.layouts.panel')

@section('title', __('Test Turnstile'))
@section('description', __('Save the keys before testing. The test does not enable registration protection.'))

@section('content')
<section class="form-card settings-narrow-card" data-turnstile-test-page>
    <x-admin.card-heading :title="__('Cloudflare Turnstile')" />
    @if ($turnstile['configured'])
        <form class="settings-form" method="POST" action="{{ route('admin.settings.registration.turnstile.verify') }}">
            @csrf
            @include('auth.registration-turnstile', ['turnstileAction' => \App\Services\Auth\RegistrationTurnstile::ACTION_TEST, 'turnstileTest' => true])
            <div class="admin-actions-panel settings-actions">
                <a class="button button-secondary" href="{{ route('admin.settings.registration') }}">{{ __('Registration settings') }}</a>
                <button class="button button-primary" type="submit">{{ __('Test Turnstile') }}</button>
            </div>
        </form>
    @else
        <p class="notice notice-warning">{{ __('Enter valid Turnstile keys and configure the site URL before enabling protection.') }}</p>
        <a class="button button-secondary" href="{{ route('admin.settings.registration') }}">{{ __('Registration settings') }}</a>
    @endif
</section>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/registration-turnstile.js') }}?v={{ cms_version() }}" defer></script>
@endpush
