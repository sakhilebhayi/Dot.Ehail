@if (session('status'))
    <x-eh.banner tone="go" role="status">{{ session('status') }}</x-eh.banner>
@endif

<section aria-labelledby="acc-identity" class="acc-section">
    <h2 id="acc-identity">Your sign-in</h2>
    <p class="acc-lead">You sign in to Dot.Ehail with your InfoDot account. Your name, email, password and two-step sign-in are managed there, so a change at InfoDot reaches every Dot platform.</p>
    <ul class="eh-list">
        <x-eh.list-row title="Change name, email or password at InfoDot" meta="Opens InfoDot in this tab" icon="external" :href="$infodotUrl" />
    </ul>
</section>

<section aria-labelledby="acc-devices" class="acc-section">
    <h2 id="acc-devices">Signed-in devices</h2>
    @if ($devices->isEmpty())
        <x-eh.empty title="No device list on this server" :heading-level="3">Signing out other devices is not available here.</x-eh.empty>
    @else
        <ul class="eh-list">
            @foreach ($devices as $device)
                <x-eh.list-row :title="$device['browser'].($device['current'] ? ' (this device)' : '')" :meta="'Last active '.$device['last_active']->diffForHumans()" icon="{{ $device['current'] ? 'success' : 'clock' }}" />
            @endforeach
        </ul>
        @if ($devices->where('current', false)->isNotEmpty())
            <form method="POST" action="{{ route('account.sign-out-others') }}" class="acc-actions">
                @csrf
                <x-eh.button type="submit" variant="secondary" icon="sign-out">Sign out other devices</x-eh.button>
            </form>
        @endif
    @endif
    <p class="acc-note">A new device signing in to your account always gets you an email.</p>
</section>

<section aria-labelledby="acc-data" class="acc-section">
    <h2 id="acc-data">Your data</h2>
    <ul class="eh-list">
        @if (Route::has('account.data-export'))
            <x-eh.list-row title="Download my data" meta="A file with what Dot.Ehail holds about you" icon="download" :href="route('account.data-export')" />
        @endif
        <x-eh.list-row title="Privacy policy" meta="What we collect, why, and for how long" icon="shield" href="/privacy-policy" />
    </ul>
</section>

<section aria-labelledby="acc-close" class="acc-section">
    <h2 id="acc-close">Close your account</h2>
    <p class="acc-lead">Closing removes your Dot.Ehail account and your name, contacts, saved places, cards and identity documents. Trips, payments, safety records and payouts stay, without your name, for as long as the law requires. Your InfoDot account is not affected. This cannot be undone.</p>
    <form method="POST" action="{{ route('account.close') }}" class="acc-close">
        @csrf
        <x-eh.field name="confirm" label="Type CLOSE to confirm" hint="You may be asked to sign in again first." autocomplete="off" autocapitalize="characters" spellcheck="false" />
        <div class="acc-actions">
            <x-eh.button type="submit" variant="danger" icon="trash">Close my account</x-eh.button>
        </div>
    </form>
</section>
