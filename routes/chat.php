<?php

use Divoto\Lodestone\Chat\ChatController;
use Illuminate\Support\Facades\Route;

Route::prefix(config('lodestone.chat.path'))->name('lodestone.chat.')->group(function () {
    // Without a file extension: many web servers never pass those on to Laravel.
    Route::get('script', [ChatController::class, 'script'])->name('script');
    Route::get('style', [ChatController::class, 'style'])->name('style');
    Route::post('{index}', [ChatController::class, 'ask'])->middleware(config('lodestone.chat.middleware'))->name('ask');
});
