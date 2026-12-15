<?php

use Illuminate\Support\Facades\Route;
use zxf\Trace\AssetController;

// 静态资源路由：按路由文件加载方式注册，避免硬依赖全局 app('router') 实例
Route::prefix('zxf/trace')->name('zxf.trace.')->group(function () {
    Route::get('assets/trace.css', [AssetController::class, 'css'])->name('trace.css');
    Route::get('assets/trace.js', [AssetController::class, 'js'])->name('trace.js');
});
