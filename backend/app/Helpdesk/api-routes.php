<?php
use App\Helpdesk\Authenticate;
use App\Helpdesk\Controller;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/helpdesk')->middleware([Authenticate::class,'throttle:miniapp'])->group(function () {
    Route::get('catalog',[Controller::class,'catalog']);
    Route::get('request-feed',[\App\Helpdesk\RequestFeed::class,'index']);
    Route::get('business-requests/{id}',[\App\Helpdesk\RequestFeed::class,'show'])->whereNumber('id');
    Route::post('business-requests/{id}/replies',[\App\Helpdesk\RequestFeed::class,'reply'])->whereNumber('id')->middleware('throttle:10,1');
    Route::get('tickets',[Controller::class,'index']);
    Route::get('summary',[Controller::class,'summary']);
    Route::post('tickets',[Controller::class,'create'])->middleware('throttle:6,1');
    Route::get('tickets/{id}',[Controller::class,'show'])->whereUuid('id');
    Route::post('tickets/{id}/close',[Controller::class,'close'])->whereUuid('id')->middleware('throttle:6,1');
    Route::post('tickets/{id}/retry',[Controller::class,'retry'])->whereUuid('id')->middleware('throttle:6,1');
    Route::post('tickets/{id}/replies/{replyId}/retry',[Controller::class,'retryReply'])->whereUuid(['id','replyId'])->middleware('throttle:10,1');
    Route::post('tickets/{id}/replies',[Controller::class,'reply'])->whereUuid('id')->middleware('throttle:10,1');
});
