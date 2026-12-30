<?php

use App\Http\Controllers\Api\V1\Content\FaqController;
use Illuminate\Support\Facades\Route;

// ONB-04: Public FAQ endpoints.


Route::get('/faqs', [FaqController::class, 'index']);
Route::get('/faqs/{faq}', [FaqController::class, 'show']);
