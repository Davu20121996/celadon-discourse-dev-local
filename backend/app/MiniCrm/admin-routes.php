<?php

use App\MiniCrm\Http\AdminController as A;
use App\MiniCrm\Http\AuthenticateCrm;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/minicrm/admin')->middleware([AuthenticateCrm::class.':staff', 'throttle:120,1'])->group(function () {
    Route::get('me', [A::class, 'me']);
    Route::patch('settings/activation', [A::class, 'setActivation']);
    Route::get('dashboard', [A::class, 'dashboard']);
    Route::get('users', [A::class, 'users']);
    Route::get('users/{user}', [A::class, 'user'])->whereNumber('user');
    Route::get('users/{user}/checkout-history', [A::class, 'userHistory'])->whereNumber('user');
    Route::put('users/{user}/staff', [A::class, 'staff'])->whereNumber('user');
    Route::get('apartments', [A::class, 'apartments']);
    Route::get('apartments/options', [A::class, 'apartmentOptions']);
    Route::post('apartments', [A::class, 'saveApartment']);
    Route::get('apartments/{apartment}', [A::class, 'apartment'])->whereNumber('apartment');
    Route::get('apartments/{apartment}/checkout-history', [A::class, 'apartmentHistory'])->whereNumber('apartment');
    Route::put('apartments/{apartment}', [A::class, 'saveApartment'])->whereNumber('apartment');
    Route::patch('apartments/{apartment}/activation', [A::class, 'setApartmentActivation'])->whereNumber('apartment');
    Route::post('apartments/{apartment}/members', [A::class, 'assign'])->whereNumber('apartment');
    Route::patch('apartments/{apartment}/members/{membership}', [A::class, 'updateMembership'])->whereNumber(['apartment', 'membership']);
    Route::delete('apartments/{apartment}/members/{membership}', [A::class, 'revoke'])->whereNumber(['apartment', 'membership']);
    Route::post('apartments/{apartment}/household-members', [A::class, 'saveHouseholdMember'])->whereNumber('apartment');
    Route::patch('apartments/{apartment}/household-members/{household}', [A::class, 'saveHouseholdMember'])->whereNumber(['apartment','household']);
    Route::delete('apartments/{apartment}/household-members/{household}', [A::class, 'revokeHouseholdMember'])->whereNumber(['apartment','household']);
    Route::get('groups', [A::class, 'groups']);
    Route::get('groups/options', [A::class, 'groupOptions']);
    Route::post('groups', [A::class, 'saveGroup']);
    Route::put('groups/{group}', [A::class, 'saveGroup'])->whereNumber('group');
    Route::match(['put', 'delete'], 'groups/{group}/users/{user}', [A::class, 'groupUser'])->whereNumber(['group', 'user']);
    Route::get('apartments/{apartment}/service-requests',[A::class,'serviceRequests'])->whereNumber('apartment');
    Route::get('verifications', [A::class, 'verifications']);
    Route::post('verifications/{verification}/glpi-ticket',[A::class,'createVerificationTicket'])->whereNumber('verification');
    Route::patch('verifications/{verification}', [A::class, 'decideVerification'])->whereNumber('verification');
    Route::post('verifications/{verification}/link', [A::class, 'retryVerificationLink'])->whereNumber('verification');
    Route::get('cards', [A::class, 'cards']);
    Route::post('apartments/{apartment}/cards', [A::class, 'createCard'])->whereNumber('apartment');
    Route::patch('cards/{card}', [A::class, 'updateCard'])->whereNumber('card');
    Route::get('voting-sessions', [A::class, 'voting']);
    Route::post('voting-sessions', [A::class, 'createVoting']);
    Route::patch('voting-sessions/{session}/close', [A::class, 'closeVoting'])->whereNumber('session');
    Route::get('voting-sessions/{session}/results', [A::class, 'votingResults'])->whereNumber('session');
    Route::patch('voting-sessions/{session}/publish', [A::class, 'publishVoting'])->whereNumber('session');
    Route::delete('voting-sessions/{session}', [A::class, 'deleteVoting'])->whereNumber('session');
    Route::match(['get', 'put'], 'voting-sessions/{session}/eligibilities', [A::class, 'eligible'])->whereNumber('session');
    Route::get('audit-logs',[A::class, 'audit']);
});
