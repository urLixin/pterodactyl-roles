<?php

use Illuminate\Support\Facades\Route;
use Pterodactyl\Roles\Http\RolesController;

// /admin/roles: root admins only (no entry in the permission map).
Route::get('/', [RolesController::class, 'index'])->name('admin.roles');
Route::post('/assign', [RolesController::class, 'assign'])->name('admin.roles.assign');
Route::get('/{role}', [RolesController::class, 'view'])->whereNumber('role')->name('admin.roles.view');
Route::patch('/{role}', [RolesController::class, 'update'])->whereNumber('role')->name('admin.roles.update');
