<?php

use Illuminate\Support\Facades\Route;

Route::fallback(function () {
    return response()->json([
        'success' => false,
        'message' => 'Not authorized. This is an API-only application.'
    ], 401);
});
