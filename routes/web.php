<?php

use App\Http\Controllers\HotelDashboardController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HotelDashboardController::class, 'index'])->name('hotel.dashboard');
