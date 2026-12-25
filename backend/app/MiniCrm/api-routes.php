<?php

use App\MiniCrm\Http\AuthenticateCrm;
use App\MiniCrm\Http\ResidentController as R;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/minicrm')->middleware([AuthenticateCrm::class.':resident', 'throttle:miniapp'])->group(function () {
    Route::get('me', [R::class, 'me']);
    Route::get('apartments/{apartment}', [R::class, 'apartment'])->whereNumber('apartment');
    Route::get('apartments/{apartment}/service-requests',[R::class,'serviceRequests'])->whereNumber('apartment');
    Route::get('my-service-requests',[R::class,'myServiceRequests']);
    Route::post('my-service-requests/{serviceRequest}/close',[R::class,'closeServiceRequest'])->whereNumber('serviceRequest')->middleware('throttle:6,1');
    Route::get('apartments/{apartment}/invitations', [R::class, 'invitations'])->whereNumber('apartment');
    Route::post('apartments/{apartment}/household-members', [R::class, 'saveHouseholdMember'])->whereNumber('apartment');
    Route::delete('apartments/{apartment}/household-members/{household}', [R::class, 'removeHouseholdMember'])->whereNumber(['apartment', 'household']);
    Route::post('apartments/{apartment}/invitations', [R::class, 'invite'])->whereNumber('apartment');
    Route::delete('apartments/{apartment}/invitations/{invitation}', [R::class, 'cancelInvite'])->whereNumber(['apartment', 'invitation']);
    Route::post('apartments/{apartment}/phone-invitations', [R::class, 'phoneInvite'])->whereNumber('apartment')->middleware('throttle:10,1');
    Route::post('invitations/phone-lookup', [R::class, 'phoneLookup'])->middleware('throttle:10,1');
    Route::post('invitations/phone-claim', [R::class, 'phoneClaim'])->middleware('throttle:10,1');
    Route::post('invitations/phone-request', [R::class, 'phoneRequest'])->middleware('throttle:10,1');
    Route::get('invitations/my-phone-requests', [R::class, 'myPhoneRequests']);
    Route::get('apartments/{apartment}/phone-requests', [R::class, 'ownerPhoneRequests'])->whereNumber('apartment');
    Route::post('apartments/{apartment}/phone-requests/{invitation}', [R::class, 'decidePhoneRequest'])->whereNumber(['apartment','invitation']);
    Route::post('phone-offers/{household}/decision', [R::class, 'decidePhoneOffer'])->whereNumber('household');
    Route::get('invitations/incoming', [R::class, 'incoming']);
    Route::post('invitations/{invitation}/accept', [R::class, 'acceptPhone'])->whereNumber('invitation');
    Route::post('invitations/accept', [R::class, 'accept']);
    Route::delete('apartments/{apartment}/members/{membership}', [R::class, 'remove'])->whereNumber(['apartment', 'membership']);
    Route::get('verifications', [R::class, 'verifications']);
    Route::get('verification-apartments', [R::class, 'verificationApartments']);
    Route::post('verifications', [R::class, 'verify']);
    Route::post('apartments/{apartment}/unlink',[R::class,'unlink'])->whereNumber('apartment')->middleware('throttle:5,1');
    Route::post('cards/{card}/face',[\App\MiniCrm\Http\CardExtensionsController::class,'upload'])->whereNumber('card')->middleware('throttle:5,1');
    Route::get('cards', [R::class, 'cards']);
    Route::post('apartments/{apartment}/cards', [R::class, 'requestCard'])->whereNumber('apartment');
    Route::post('cards/{card}/report-lost', [R::class, 'reportLost'])->whereNumber('card');
    Route::get('voting-sessions', [R::class, 'voting']);
    Route::post('voting-sessions/{session}/ballots', [R::class, 'castVote'])->whereNumber('session');
});
