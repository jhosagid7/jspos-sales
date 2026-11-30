<?php

namespace Tests\Feature;

use App\Livewire\CashCount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CashCountButtonsVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private function makeCashCount()
    {
        $this->actingAs(User::factory()->create());

        return Livewire::test(CashCount::class);
    }

    private function buttonsHidden(string $html): bool
    {
        preg_match_all('/<button[^>]*wire:click\.prevent="(printCC|openPdfPreview)"[^>]*>/s', $html, $m);
        $this->assertCount(2, $m[0], 'Print and PDF buttons must be rendered in the DOM');
        foreach ($m[0] as $tag) {
            if (!str_contains($tag, 'd-none')) {
                return false;
            }
        }

        return true;
    }

    public function test_buttons_hidden_when_no_movements(): void
    {
        $html = $this->makeCashCount()->html();
        $this->assertTrue($this->buttonsHidden($html));
    }

    public function test_buttons_visible_when_only_credit_payments_received(): void
    {
        $html = $this->makeCashCount()
            ->set('totalSales', 0)
            ->set('totalPayments', 1531.07)
            ->set('grandTotalIncomeUSD', 1531.07)
            ->html();

        $this->assertFalse($this->buttonsHidden($html));
    }

    public function test_buttons_visible_when_sales_exist(): void
    {
        $html = $this->makeCashCount()
            ->set('totalSales', 50)
            ->html();

        $this->assertFalse($this->buttonsHidden($html));
    }
}
