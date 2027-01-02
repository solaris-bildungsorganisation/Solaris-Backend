<?php

use App\Http\Controllers\Api\V1\Content\ContactInfoController;
use Illuminate\Support\Facades\Route;

// ONB-07: public platform contact info (no auth).
Route::get('/contact-info', ContactInfoController::class);
