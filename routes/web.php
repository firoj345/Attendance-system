<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\SocialAuthController;

Route::get('/', function () {
    return view('welcome');
});


Route::view('/{any}', 'welcome')->where('any', '.*');
Route::view('/{any}/{any1}', 'welcome')->where('any', 'any', '.*');

