<?php

use App\Http\Middleware\EnsureBackendAdminEnabled;
use App\QaCenter\Http\EnsureQaEnabled;
use App\QaCenter\Http\QaController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/qa-center')->name('admin.qa.')->middleware([
    EnsureBackendAdminEnabled::class, EnsureQaEnabled::class, 'auth:backend_admin', 'auth.session', 'throttle:120,1',
])->group(function () {
    Route::get('/', [QaController::class,'index'])->name('index');
    Route::get('/catalog',[QaController::class,'catalog'])->name('catalog');
    Route::post('/runs',[QaController::class,'create'])->name('create');
    Route::get('/runs/{run}',[QaController::class,'run'])->whereNumber('run')->name('run');
    Route::post('/runs/{run}/fixtures',[QaController::class,'fixtures'])->whereNumber('run')->name('fixtures');
    Route::get('/runs/{run}/cases/{case}',[QaController::class,'testCase'])->whereNumber(['run','case'])->name('case');
    Route::post('/runs/{run}/cases/{case}',[QaController::class,'save'])->whereNumber(['run','case'])->name('save');
    Route::get('/runs/{run}/export',[QaController::class,'export'])->whereNumber('run')->name('export');
    Route::get('/evidence/{evidence}',[QaController::class,'evidence'])->whereNumber('evidence')->name('evidence');
    Route::get('/styles', fn()=>response()->file(resource_path('QaCenter/qa.css'),['Content-Type'=>'text/css; charset=UTF-8']))->name('styles');
});
