<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureCashRegisterIsOpen;
use App\Models\CashRegister;
use App\Models\Configuration;
use App\Models\User;
use App\Services\CashRegisterService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class CashRegisterOptionalModeTest extends TestCase
{
    use DatabaseTransactions;

    public function test_when_disabled_middleware_allows_pos_and_service_auto_opens_register(): void
    {
        $config = Configuration::first() ?? Configuration::create(['business_name' => 'Cell Tech']);
        $config->update(['require_cash_register_open' => false]);

        $user = User::factory()->create();
        Auth::login($user);

        $svc = app(CashRegisterService::class);
        $this->assertFalse($svc->hasOpenRegister($user->id));

        $middleware = new EnsureCashRegisterIsOpen($svc);
        $response = $middleware->handle(Request::create('/sales', 'GET'), fn() => new Response('POS_OK', 200));
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals('POS_OK', $response->getContent());

        // Auto-opens silent continuous register on demand and reuses it without duplicates
        $reg1 = $svc->getActiveCashRegister($user->id);
        $this->assertNotNull($reg1);
        $this->assertEquals('open', $reg1->status);

        $reg2 = $svc->getActiveCashRegister($user->id);
        $this->assertEquals($reg1->id, $reg2->id);
        $this->assertEquals(1, CashRegister::where('user_id', $user->id)->where('status', 'open')->count());
    }

    public function test_when_enabled_middleware_redirects_and_service_does_not_auto_open(): void
    {
        $config = Configuration::first() ?? Configuration::create(['business_name' => 'Strict Client']);
        $config->update([
            'require_cash_register_open' => true,
            'enable_shared_cash_register' => false,
        ]);

        $user = User::factory()->create();
        Auth::login($user);

        $svc = app(CashRegisterService::class);
        $this->assertNull($svc->getActiveCashRegister($user->id));

        $middleware = new EnsureCashRegisterIsOpen($svc);
        $response = $middleware->handle(Request::create('/sales', 'GET'), fn() => new Response('POS_OK', 200));
        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringContainsString('cash-register', $response->headers->get('Location'));
    }
}
