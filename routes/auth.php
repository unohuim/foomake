<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\ConfirmablePasswordController;
use App\Http\Controllers\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Auth\EmailVerificationPromptController;
use App\Http\Controllers\Auth\InvitedRegisteredUserController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\Auth\WebsiteSignInController;
use Illuminate\Support\Facades\Route;

Route::get('sign-in/magic', [WebsiteSignInController::class, 'magic'])
    ->middleware('throttle:30,1,website-magic-open')->name('website.magic.open');
Route::post('sign-in/magic', [WebsiteSignInController::class, 'consumeMagic'])
    ->middleware('throttle:20,1,website-magic-consume');
Route::get('sign-in/iq', [WebsiteSignInController::class, 'iq'])->middleware('throttle:30,1,website-iq-open');
Route::post('sign-in/iq', [WebsiteSignInController::class, 'consumeIq'])->middleware('throttle:20,1,website-iq-consume');

Route::middleware('guest')->group(function () {
    Route::post('register', [RegisteredUserController::class, 'store'])
        ->name('register');

    Route::get('login', static fn () => redirect('/?auth=login'));

    Route::post('login', [AuthenticatedSessionController::class, 'store'])
        ->name('login');

    Route::get('account/activation/{legacy?}', static fn () => redirect('/login'))
        ->where('legacy', '.*');

    Route::post('sign-in/magic/request', [WebsiteSignInController::class, 'requestMagic'])
        ->middleware('throttle:10,1,website-magic-request')->name('website.magic.request');

    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');

    Route::get('invitations/{token}/register', [InvitedRegisteredUserController::class, 'create'])
        ->name('invitations.register');

    Route::post('invitations/{token}/register', [InvitedRegisteredUserController::class, 'store'])
        ->name('invitations.register.store');
});

Route::middleware('auth')->group(function () {
    Route::get('verify-email', EmailVerificationPromptController::class)
        ->name('verification.notice');

    Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])
        ->name('password.confirm');

    Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);

    Route::put('password', [PasswordController::class, 'update'])->name('password.update');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->name('logout');
});
