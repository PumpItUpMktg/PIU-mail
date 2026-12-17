<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

// Laravel skips its forgery (CSRF) check while tests run, so a webhook posting
// test can pass while the live route answers 419. Check the route's middleware
// list itself: outside services (Lob, Twilio, SQID) never send a CSRF token.
it('runs no forgery check on outside webhooks', function (string $name) {
    $route = Route::getRoutes()->getByName($name);

    expect($route)->not->toBeNull();

    $middleware = collect(app('router')->gatherRouteMiddleware($route));

    expect($middleware->contains(
        fn ($m) => is_string($m) && is_a($m, PreventRequestForgery::class, true)
    ))->toBeFalse();
})->with(['webhooks.lob', 'webhooks.twilio-sms', 'webhooks.sqid']);
