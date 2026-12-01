<?php

namespace Tests\Unit;

use App\Domain\Business\Seams\BusinessPaymentMethodResolver;
use App\Domain\Dispatch\Contracts\PaymentMethodResolver;
use App\Domain\Fleet\FleetAwareDriverEligibility;
use App\Domain\Verification\DriverEligibility as VerificationEligibility;
use App\Providers\EhailIntegrationServiceProvider;
use Tests\TestCase;

/**
 * EA-7 (Q-01): which implementation answers each cross-domain seam depends on provider order
 * (bootstrap/providers.php: the integration provider must stay last). This pins the outcome, so a reordered or
 * newly added provider that silently rebinds a seam fails here instead of in production.
 */
class ProviderBindingsTest extends TestCase
{
    public function test_every_integration_seam_resolves_to_its_integration_binding(): void
    {
        $provider = new EhailIntegrationServiceProvider($this->app);

        // Seams another domain deliberately wraps (it extends the integration binding, it does not replace it).
        $decorated = [
            PaymentMethodResolver::class => BusinessPaymentMethodResolver::class,
        ];

        foreach ($provider->bindings as $contract => $implementation) {
            $expected = $decorated[$contract] ?? $implementation;
            $this->assertInstanceOf($expected, $this->app->make($contract), "{$contract} must resolve to {$expected}");
        }
    }

    public function test_the_integration_provider_stays_after_every_ehail_provider(): void
    {
        $order = array_values(array_filter(require base_path('bootstrap/providers.php'), fn ($p) => str_contains($p, 'Ehail')));

        $this->assertSame(EhailIntegrationServiceProvider::class, end($order));
    }

    public function test_the_verification_gate_is_fleet_aware(): void
    {
        $this->assertInstanceOf(FleetAwareDriverEligibility::class, $this->app->make(VerificationEligibility::class));
    }
}
