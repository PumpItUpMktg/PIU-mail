<?php

use App\Enums\Role;
use App\Http\Controllers\SqidWebhookController;
use App\Models\SqidEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create(['slug' => 'pump-it-up-marketing']);
    config(['piu.sqid.webhook_username' => 'sqid', 'piu.sqid.webhook_password' => 'long-random-password', 'piu.sqid.tenant' => 'pump-it-up-marketing']);
});

function sqidPost(array|string $body, ?string $user = 'sqid', ?string $pass = 'long-random-password')
{
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($user !== null) {
        $headers['HTTP_AUTHORIZATION'] = 'Basic '.base64_encode($user.':'.$pass);
    }

    return test()->call('POST', '/webhooks/sqid', [], [], [], $headers, is_string($body) ? $body : json_encode($body));
}

function sqidSample(array $extra = []): array
{
    return array_replace(['type' => 'visitor.identification.created.v2', 'sandbox' => true, 'data' => ['person' => ['name' => 'Test Visitor']]], $extra);
}

it('keeps a delivery exactly as SQID sent it, for the SQID company', function () {
    sqidPost(sqidSample())->assertOk()->assertJson(['ok' => true, 'duplicate' => false]);

    $e = SqidEvent::withoutGlobalScopes()->sole();
    expect($e->tenant_id)->toBe($this->tenant->id)
        ->and($e->type)->toBe('visitor.identification.created.v2')
        ->and($e->sandbox)->toBeTrue()
        ->and($e->payload)->toEqual(sqidSample())
        ->and(Cache::get(SqidWebhookController::LAST_EVENT_KEY))->not->toBeNull();
});

it('marks a delivery without "sandbox": true as live', function () {
    sqidPost(['type' => 'visitor.identification.created.v2', 'data' => []])->assertOk();

    expect(SqidEvent::withoutGlobalScopes()->sole()->sandbox)->toBeFalse();
});

it('keeps a resent delivery once', function () {
    sqidPost(sqidSample())->assertOk();
    sqidPost(sqidSample())->assertOk()->assertJson(['duplicate' => true]);

    expect(SqidEvent::withoutGlobalScopes()->count())->toBe(1);
});

it('refuses a wrong or missing password and keeps nothing', function () {
    sqidPost(sqidSample(), 'sqid', 'wrong')->assertStatus(401)->assertHeader('WWW-Authenticate');
    sqidPost(sqidSample(), 'other', 'long-random-password')->assertStatus(401);
    sqidPost(sqidSample(), null)->assertStatus(401);
    test()->call('POST', '/webhooks/sqid', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Basic not-base64!'], json_encode(sqidSample()))
        ->assertStatus(401);

    expect(SqidEvent::withoutGlobalScopes()->count())->toBe(0);
});

it('stays closed until both the username and password are set', function () {
    config(['piu.sqid.webhook_password' => '']);
    sqidPost(sqidSample(), 'sqid', '')->assertStatus(503);

    config(['piu.sqid.webhook_password' => 'long-random-password', 'piu.sqid.webhook_username' => null]);
    sqidPost(sqidSample(), '', 'long-random-password')->assertStatus(503);

    expect(SqidEvent::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses bodies that are not a SQID event, too large, or for no company', function () {
    sqidPost('not json')->assertStatus(422);
    sqidPost(['data' => []])->assertStatus(422);
    sqidPost(['type' => ''])->assertStatus(422);

    config(['piu.sqid.max_body_kb' => 1]);
    sqidPost(sqidSample(['data' => ['blob' => str_repeat('x', 2048)]]))->assertStatus(413);

    config(['piu.sqid.max_body_kb' => 512, 'piu.sqid.tenant' => 'no-such-company']);
    sqidPost(sqidSample())->assertStatus(503);

    expect(SqidEvent::withoutGlobalScopes()->count())->toBe(0);
});

it('shows deliveries in admin to super admins only', function () {
    sqidPost(sqidSample())->assertOk();
    $admin = User::factory()->superAdmin()->create();

    $this->actingAs($admin)->get('/admin/website-visitors')->assertOk()->assertSee('Sandbox test')->assertSee('Sandbox (not used)');
    $this->actingAs(User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => Role::Office]))->get('/admin/website-visitors')->assertForbidden();
});
