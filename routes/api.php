<?php

use App\Http\Controllers\Api\NodeAgentController;
use App\Http\Controllers\Api\NodeRegistrationController;
use App\Http\Controllers\Api\NodeUserListController;
use App\Http\Controllers\Api\TrafficReportController;
use Illuminate\Support\Facades\Route;

/*
| Reports are authenticated with a per-node shared secret (`nodes.password`)
| rather than a user session, so they can be pushed by the node agents.
*/
Route::post('/nodes/{node}/traffic', TrafficReportController::class)
    ->middleware('throttle:120,1')
    ->name('api.nodes.traffic');

/*
| The agent's account list. Polled once a minute per node and throttled well
| above that, so a wedged agent cannot hammer the panel.
*/
Route::get('/nodes/{node}/users', NodeUserListController::class)
    ->middleware('throttle:120,1')
    ->name('api.nodes.users');

/*
| The agent script itself, for self-update. Same credential as the rest: the node
| proves who it is with `nodes.password`, and the body carries no secrets.
*/
Route::get('/nodes/{node}/agent', NodeAgentController::class)
    ->middleware('throttle:60,1')
    ->name('api.nodes.agent');

/*
| Redeems a single-use install token. Unauthenticated on purpose: the token is
| the credential and the caller has no session. Throttled because a 404 here
| still costs a database lookup, and the token space is large enough that
| guessing is not the threat — spraying is.
*/
Route::post('/nodes/register', NodeRegistrationController::class)
    ->middleware('throttle:10,1')
    ->name('api.nodes.register');
