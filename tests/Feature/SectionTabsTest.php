<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('switches between grouped pages from the header, not from a column beside the page', function () {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));

    $html = $this->get(route('admin.payments.record'))->assertOk()->getContent();
    $header = substr($html, strpos($html, 'class="ba-header"'), strpos($html, 'id="ba-main-content"') - strpos($html, 'class="ba-header"'));

    expect($header)->toContain('ba-section-tabs')->toContain('M-Pesa payments')->toContain('aria-current="page"')
        ->and(substr($html, strpos($html, 'id="ba-main-content"')))->not->toContain('ba-section-tabs');
    $this->get(route('admin.customers.index'))->assertOk()->assertDontSee('ba-section-tabs', false);
});
