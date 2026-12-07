<?php

use App\Http\Controllers\Api\AuthenticationController;
use App\Http\Controllers\Api\TherapistController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserManagementController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;


Route::prefix('v1')->group(function() {

    require __DIR__ . '/api/v1/_index.php';

    // (Se eliminó GET password/test: era pública y permitía adivinar contraseñas)
}); 
