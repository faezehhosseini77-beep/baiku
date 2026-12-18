<?php

use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('throttle:catalog')->group(function () {
    Route::get('/health', function () {
        return response()->json([
            'status' => 'ok',
            'app' => config('app.name'),
        ]);
    });
});
