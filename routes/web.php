<?php

use App\Http\Controllers\Admin\AdminHubController;
use App\Http\Controllers\Admin\MarketingController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Auth\EmailVerificationGraceBannerController;
use App\Http\Controllers\Auth\IqHumanAuthorizationController;
use App\Http\Controllers\Auth\IqInstallationEnrollmentController;
use App\Http\Controllers\BillingCheckoutController;
use App\Http\Controllers\BillingWebhookController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\IqAgencyManagementController;
use App\Http\Controllers\IqAgencyPortfolioController;
use App\Http\Controllers\IqDomainMigrationController;
use App\Http\Controllers\IqHandoverController;
use App\Http\Controllers\IqCatalogController;
use App\Http\Controllers\IqCheckoutController;
use App\Http\Controllers\IqPriceDraftController;
use App\Http\Controllers\IqSandboxArchiveController;
use App\Http\Controllers\IqSiteUpdatePolicyController;
use App\Http\Controllers\IqSupportUploadController;
use App\Http\Controllers\IqBillingController;
use App\Http\Controllers\IqPublisherTrustController;
use App\Http\Controllers\IqPublisherReleaseController;
use App\Http\Controllers\IqPublisherCommandController;
use App\Http\Controllers\IqWorkspaceController;
use App\Http\Controllers\MrpTrialController;
use App\Http\Controllers\InventoryCountController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\ItemPurchaseOptionPriceController;
use App\Http\Controllers\MakeOrderController;
use App\Http\Controllers\MarketingPageController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\MaterialDraftPurchaseOrderController;
use App\Http\Controllers\MaterialPurchaseOrderController;
use App\Http\Controllers\MaterialSupplierPackageController;
use App\Http\Controllers\NavigationStateController;
use App\Http\Controllers\NoteController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerContactController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfileConnectorController;
use App\Http\Controllers\PublicHomeController;
use App\Http\Controllers\PublicPrivacyController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PurchaseOrderLineController;
use App\Http\Controllers\PurchaseOrderReceiptController;
use App\Http\Controllers\PurchaseOrderShortClosureController;
use App\Http\Controllers\PurchaseOrderStatusController;
use App\Http\Controllers\PurchaseOrderWorkflowController;
use App\Http\Controllers\RecipeController;
use App\Http\Controllers\SalesOrderController;
use App\Http\Controllers\SalesOrderLineController;
use App\Http\Controllers\SalesOrderStatusController;
use App\Http\Controllers\SalesProductController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierPurchaseOrderController;
use App\Http\Controllers\SupplierPurchaseOptionController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaskCompletionController;
use App\Http\Controllers\UomCategoryController;
use App\Http\Controllers\UomConversionController;
use App\Http\Controllers\UomController;
use App\Http\Controllers\WorkflowStageController;
use App\Http\Controllers\WorkflowTaskTemplateController;
use App\Http\Controllers\WordPressPluginApiController;
use App\Http\Middleware\CaptureVisitorAttribution;
use App\Http\Middleware\EnsureEmailVerifiedOrInGracePeriod;
use App\Http\Middleware\EnsureTenantBillingAccess;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', PublicHomeController::class);

Route::get('/learn/{slug}', [MarketingPageController::class, 'show'])
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        ValidateCsrfToken::class,
        VerifyCsrfToken::class,
    ])
    ->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('marketing.pages.show');

Route::get('/sitemap.xml', [MarketingPageController::class, 'sitemap'])
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        ValidateCsrfToken::class,
        VerifyCsrfToken::class,
    ])
    ->name('marketing.sitemap');

Route::get('/privacy', PublicPrivacyController::class)
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        ValidateCsrfToken::class,
        VerifyCsrfToken::class,
    ])
    ->name('privacy');

Route::post('/internal/wordpress-directory-sync', [IqCatalogController::class, 'scheduledSync'])
    ->withoutMiddleware([CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
        ValidateCsrfToken::class, VerifyCsrfToken::class])
    ->middleware('throttle:3,1,iq-directory-runner');

Route::post('/internal/referrals-launch-catalog', [IqCatalogController::class, 'launchStripeCatalog'])
    ->withoutMiddleware([CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
        ValidateCsrfToken::class, VerifyCsrfToken::class])
    ->middleware('throttle:3,1,iq-referrals-launch-catalog');

Route::post('/billing/stripe/webhook', [BillingWebhookController::class, 'store'])
    ->withoutMiddleware([CaptureVisitorAttribution::class, ValidateCsrfToken::class, VerifyCsrfToken::class])
    ->name('billing.stripe.webhook');

Route::post('/billing/stripe/referrals-webhook', [BillingWebhookController::class, 'commercial'])
    ->withoutMiddleware([CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
        ValidateCsrfToken::class, VerifyCsrfToken::class])
    ->name('billing.stripe.referrals-webhook');

Route::prefix('/api/wordpress-plugin')
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        ValidateCsrfToken::class,
        VerifyCsrfToken::class,
    ])
    ->group(function (): void {
        Route::post('/pairing/start', [WordPressPluginApiController::class, 'startPairing'])
            ->name('api.wordpress-plugin.pairing.start');
        Route::post('/pairing/complete', [WordPressPluginApiController::class, 'completePairing'])
            ->name('api.wordpress-plugin.pairing.complete');
        Route::get('/status', [WordPressPluginApiController::class, 'status'])
            ->name('api.wordpress-plugin.status');
    });

Route::get('/iq/{section?}', [IqWorkspaceController::class, 'show'])
    ->middleware(['auth', EnsureEmailVerifiedOrInGracePeriod::class])
    ->whereIn('section', ['products', 'websites', 'subscriptions', 'licenses', 'discover', 'support'])
    ->name('iq.index');

Route::prefix('/iq/agency')->middleware(['auth', 'verified'])->group(function (): void {
    Route::get('/', [IqAgencyManagementController::class, 'index'])->name('iq.agency.index');
    Route::post('/approvals', [IqAgencyManagementController::class, 'requestApproval'])
        ->middleware('throttle:5,60,iq-agency-email')->name('iq.agency.request');
    Route::get('/approvals/{approval}', [IqAgencyManagementController::class, 'review'])
        ->whereUuid('approval')->middleware(['signed', 'throttle:30,1,iq-agency-approval'])->name('iq.agency.approval');
    Route::post('/approvals/{approval}', [IqAgencyManagementController::class, 'confirm'])
        ->whereUuid('approval')->middleware(['signed', 'throttle:30,1,iq-agency-approval']);
});

Route::get('/api/commercial/v1/billing/subscriptions', [IqBillingController::class, 'index'])
    ->middleware('throttle:30,1,iq-billing-read');
Route::get('/api/commercial/v1/billing/documents', [IqBillingController::class, 'documents'])
    ->middleware('throttle:30,1,iq-billing-documents');
Route::prefix('/api/commercial/v1/billing')->withoutMiddleware([
    CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
    ValidateCsrfToken::class, VerifyCsrfToken::class,
])->middleware('throttle:30,1,iq-billing-changes')->group(function (): void {
    Route::post('/subscriptions/{subscriptionId}/previews', [IqBillingController::class, 'previewChange'])->whereUuid('subscriptionId');
    Route::post('/subscriptions/{subscriptionId}/changes', [IqBillingController::class, 'confirmChange'])->whereUuid('subscriptionId');
    Route::get('/operations/{operationId}', [IqBillingController::class, 'changeStatus'])->whereUuid('operationId');
});
Route::post('/api/commercial/v1/billing/portal', [IqBillingController::class, 'portal'])
    ->withoutMiddleware([CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
        ValidateCsrfToken::class, VerifyCsrfToken::class])
    ->middleware('throttle:12,1,iq-billing-portal');

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::prefix('/admin/iq-commercial/support')->middleware('throttle:12,1')->group(function (): void {
        Route::post('/submissions/{submissionId}/close', [IqSupportUploadController::class, 'close'])->whereUuid('submissionId');
        Route::post('/attachments/{attachmentId}/retain', [IqSupportUploadController::class, 'retain'])->whereUuid('attachmentId');
        Route::delete('/attachments/{attachmentId}', [IqSupportUploadController::class, 'deleteAttachment'])->whereUuid('attachmentId');
    });
    Route::prefix('/api/commercial/v1/admin/support')->middleware('throttle:30,1')->group(function (): void {
        Route::get('/submissions', [IqSupportUploadController::class, 'review']);
        Route::get('/submissions/{submissionId}', [IqSupportUploadController::class, 'detail'])->whereUuid('submissionId');
        Route::get('/attachments/{attachmentId}', [IqSupportUploadController::class, 'grant'])->whereUuid('attachmentId');
        Route::get('/attachments/{attachmentId}/file', [IqSupportUploadController::class, 'download'])
            ->whereUuid('attachmentId')->name('admin.iq-commercial.support-file');
    });
    Route::post('/api/commercial/v1/admin/handovers/{handoverId}/extensions', [IqHandoverController::class, 'extend'])
        ->whereUuid('handoverId')->middleware('throttle:12,1');
    Route::post('/api/commercial/v1/admin/domain-migrations/{migrationId}/extensions', [IqDomainMigrationController::class, 'extend'])
        ->whereUuid('migrationId')->middleware('throttle:12,1');
    Route::post('/api/commercial/v1/admin/update-requests', [IqPublisherCommandController::class, 'store'])
        ->middleware('throttle:12,1')->name('admin.iq-commercial.force-updates');
    Route::post('/api/commercial/v1/admin/rollback-requests', [IqPublisherCommandController::class, 'store'])
        ->middleware('throttle:12,1')->name('admin.iq-commercial.rollback');
    Route::get('/api/commercial/v1/admin/update-requests/{batchId}', [IqPublisherCommandController::class, 'show'])->whereUuid('batchId');
    Route::get('/api/commercial/v1/admin/releases', [IqPublisherReleaseController::class, 'index'])
        ->name('admin.iq-commercial.releases');
    Route::post('/api/commercial/v1/admin/products/{productId}/release-candidates', [IqPublisherReleaseController::class, 'store'])
        ->middleware('throttle:12,1')->name('admin.iq-commercial.release-candidates');
    Route::post('/api/commercial/v1/admin/releases/{releaseId}/actions', [IqPublisherReleaseController::class, 'moderate'])
        ->whereUuid('releaseId')->middleware('throttle:12,1')->name('admin.iq-commercial.release-actions');
    Route::post('/admin/iq-commercial/trust/{purpose}', [IqPublisherTrustController::class, 'store'])
        ->whereIn('purpose', ['entitlement', 'release'])->middleware('throttle:12,1')
        ->name('admin.iq-commercial.trust');
    Route::get('/admin/iq-commercial', [IqWorkspaceController::class, 'publisher'])
        ->name('admin.iq-commercial.index');
    Route::get('/admin/iq-commercial/analytics', [IqWorkspaceController::class, 'analytics'])
        ->name('admin.iq-commercial.analytics');
    Route::put('/admin/iq-commercial/analytics/{plugin}/keywords', [IqWorkspaceController::class, 'saveKeywords'])
        ->where('plugin', '[a-z0-9][a-z0-9-]{0,99}')->middleware('throttle:8,1,iq-directory-keywords')
        ->name('admin.iq-commercial.analytics.keywords');
    Route::get('/admin/iq-commercial/installations', [IqWorkspaceController::class, 'installations'])
        ->name('admin.iq-commercial.installations');
    Route::get('/admin/iq-commercial/installations/{site}', [IqWorkspaceController::class, 'installationDetail'])
        ->whereUuid('site')->name('admin.iq-commercial.installations.show');
    Route::get('/admin/iq-commercial/catalog', [IqCatalogController::class, 'publisher'])
        ->name('admin.iq-commercial.catalog');
    Route::post('/admin/iq-commercial/catalog/sync', [IqCatalogController::class, 'sync'])
        ->middleware('throttle:3,1,iq-catalog-sync')->name('admin.iq-commercial.catalog.sync');
    Route::post('/admin/iq-commercial/catalog/founding-enrollment', [IqCatalogController::class, 'setFoundingEnrollment'])
        ->middleware('throttle:8,1,iq-founding-enrollment')->name('admin.iq-commercial.catalog.founding-enrollment');
    Route::post('/admin/iq-commercial/catalog', [IqCatalogController::class, 'store'])
        ->middleware('throttle:12,1')
        ->name('admin.iq-commercial.catalog.store');
    Route::put('/admin/iq-commercial/catalog/{productId}', [IqCatalogController::class, 'update'])
        ->middleware('throttle:12,1')
        ->name('admin.iq-commercial.catalog.update');
    Route::post('/admin/iq-commercial/catalog/{productId}/price-drafts', [IqPriceDraftController::class, 'store'])
        ->middleware('throttle:12,1')
        ->name('admin.iq-commercial.catalog.price-draft');
});

Route::post('/admin/billing/mrp-trial', [MrpTrialController::class, 'store'])
    ->middleware(['auth', EnsureEmailVerifiedOrInGracePeriod::class, 'throttle:6,1'])
    ->name('billing.mrp-trial.store');

Route::post('/api/commercial/v1/internal/github-release-candidates', [IqPublisherReleaseController::class, 'github'])
    ->middleware('throttle:10,1,iq-candidate-ci')->withoutMiddleware([
        CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
        ValidateCsrfToken::class, VerifyCsrfToken::class,
    ]);

Route::get('/api/commercial/v1/trust/keysets/{purpose}', [IqPublisherTrustController::class, 'show'])
    ->whereIn('purpose', ['entitlement', 'release'])->middleware('throttle:60,1')
    ->withoutMiddleware([CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
        ValidateCsrfToken::class, VerifyCsrfToken::class]);

Route::prefix('/api/commercial/v1/catalog')
    ->withoutMiddleware([
        CaptureVisitorAttribution::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        ValidateCsrfToken::class,
        VerifyCsrfToken::class,
    ])
    ->group(function (): void {
        Route::get('/', [IqCatalogController::class, 'list'])->name('commercial.catalog.index');
        Route::get('/{productId}', [IqCatalogController::class, 'show'])->name('commercial.catalog.show');
    });

Route::prefix('/api/commercial/v1/iq')->withoutMiddleware([
    CaptureVisitorAttribution::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    ValidateCsrfToken::class,
    VerifyCsrfToken::class,
])->group(function (): void {
    Route::post('human-auth/requests', [IqHumanAuthorizationController::class, 'start'])->middleware('throttle:20,1');
    Route::post('human-auth/requests/{challengeId}/email-verifications', [IqHumanAuthorizationController::class, 'verifyEmail'])
        ->whereUuid('challengeId')->middleware('throttle:30,1');
    Route::post('human-auth/requests/{challengeId}/exchange', [IqHumanAuthorizationController::class, 'exchange'])
        ->whereUuid('challengeId')->middleware('throttle:30,1');
    Route::get('human-session', [IqHumanAuthorizationController::class, 'accountStatus'])->middleware('throttle:30,1');
    Route::post('website-verification', [IqHumanAuthorizationController::class, 'rememberWebsiteVerification'])
        ->middleware('throttle:12,1,iq-website-verify');
    Route::get('website-verification', [IqHumanAuthorizationController::class, 'websiteVerificationStatus'])
        ->middleware('throttle:30,1,iq-website-verification-status');
    Route::delete('website-verification', [IqHumanAuthorizationController::class, 'forgetWebsiteVerification'])
        ->middleware('throttle:12,1,iq-website-verify');
    Route::post('website-sign-in/grants', [IqHumanAuthorizationController::class, 'issueWebsiteSignIn'])
        ->middleware('throttle:12,1,iq-website-sign-in');
    Route::delete('human-session', [IqHumanAuthorizationController::class, 'revoke'])->middleware('throttle:30,1');
    Route::post('enrollment', [IqInstallationEnrollmentController::class, 'start'])->middleware('throttle:15,1,iq-enroll');
    Route::post('enrollment/{id}/proof', [IqInstallationEnrollmentController::class, 'proof'])
        ->whereUuid('id')->middleware('throttle:30,1,iq-proof');
    Route::post('enrollment/{id}/exchange', [IqInstallationEnrollmentController::class, 'exchange'])
        ->whereUuid('id')->middleware('throttle:20,1,iq-exchange');
    Route::post('installation-rotation', [IqInstallationEnrollmentController::class, 'rotate'])->middleware('throttle:20,1,iq-rotation');
    Route::get('agency/clients', [IqAgencyPortfolioController::class, 'clients'])->middleware('throttle:30,1');
    Route::post('agency/client-intents', [IqAgencyPortfolioController::class, 'createClientIntent'])->middleware('throttle:30,1');
    Route::post('agency/clients', [IqAgencyPortfolioController::class, 'createClient'])->middleware('throttle:30,1');
    Route::post('agency/handovers', [IqHandoverController::class, 'create'])->middleware('throttle:20,1');
    Route::get('agency/handovers/{handoverId}', [IqHandoverController::class, 'show'])->whereUuid('handoverId')->middleware('throttle:30,1');
    Route::get('agency/portfolio', [IqAgencyPortfolioController::class, 'portfolio'])->middleware('throttle:30,1');
});

Route::prefix('/api/commercial/v1/sites/{siteId}/products/{productId}/update-policy')->withoutMiddleware([
    CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
    ValidateCsrfToken::class, VerifyCsrfToken::class,
])->middleware('throttle:20,1,iq-update-policy')->group(function (): void {
    Route::get('/', [IqSiteUpdatePolicyController::class, 'show'])->whereUuid('siteId');
    Route::put('/', [IqSiteUpdatePolicyController::class, 'update'])->whereUuid('siteId');
});

Route::prefix('/api/commercial/v1/products/{productId}/site-priority')->withoutMiddleware([
    CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
    ValidateCsrfToken::class, VerifyCsrfToken::class,
])->middleware('throttle:20,1,iq-site-priority')->group(function (): void {
    Route::get('/', [IqAgencyPortfolioController::class, 'sitePriority']);
    Route::put('/', [IqAgencyPortfolioController::class, 'saveSitePriority']);
});

Route::prefix('/api/commercial/v1/sites/{siteId}')->withoutMiddleware([
    CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
    ValidateCsrfToken::class, VerifyCsrfToken::class,
])->middleware('throttle:20,1,iq-agency-assignment')->group(function (): void {
    Route::post('products/{productId}/actions', [IqAgencyPortfolioController::class, 'moveAssignment'])->whereUuid('siteId');
    Route::post('domain-migrations', [IqDomainMigrationController::class, 'start'])->whereUuid('siteId');
    Route::get('domain-migrations/{migrationId}', [IqDomainMigrationController::class, 'show'])->whereUuid('siteId')->whereUuid('migrationId');
    Route::post('domain-migrations/{migrationId}/end', [IqDomainMigrationController::class, 'close'])->whereUuid('siteId')->whereUuid('migrationId');
    Route::get('operations/{operationId}', [IqAgencyPortfolioController::class, 'siteOperation'])->whereUuid('siteId')->whereUuid('operationId');
});

Route::post('/api/commercial/v1/handover/accept', [IqHandoverController::class, 'accept'])->withoutMiddleware([
    CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
    ValidateCsrfToken::class, VerifyCsrfToken::class,
])->middleware('throttle:20,1,iq-handover-accept');

Route::prefix('/api/commercial/v1/installation')->withoutMiddleware([
    CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
    ValidateCsrfToken::class, VerifyCsrfToken::class,
])->middleware('throttle:30,1,iq-installation')->group(function (): void {
    Route::get('context', [IqInstallationEnrollmentController::class, 'context']);
    Route::put('product-inventory', [IqInstallationEnrollmentController::class, 'reportProductInventory']);
    Route::post('entitlements', [IqInstallationEnrollmentController::class, 'entitlement']);
    Route::post('update-commands/claim', [IqPublisherCommandController::class, 'claim']);
    Route::get('update-commands/{commandId}/archive', [IqPublisherCommandController::class, 'download'])->whereUuid('commandId');
    Route::post('update-commands/{commandId}/outcomes', [IqPublisherCommandController::class, 'report'])->whereUuid('commandId');
    Route::post('manifests', [IqSandboxArchiveController::class, 'manifest']);
    Route::delete('credentials', [IqInstallationEnrollmentController::class, 'revoke']);
});

Route::prefix('/api/commercial/v1/support/uploads')->withoutMiddleware([
    CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
    ValidateCsrfToken::class, VerifyCsrfToken::class,
])->middleware('throttle:12,1,iq-support-upload')->group(function (): void {
    Route::post('/', [IqSupportUploadController::class, 'start']);
    Route::put('/{grantId}', [IqSupportUploadController::class, 'receive'])->whereUuid('grantId')->name('iq.support.upload');
});

Route::post('/api/commercial/v1/support/submissions', [IqSupportUploadController::class, 'submit'])
    ->withoutMiddleware([CaptureVisitorAttribution::class,
        ValidateCsrfToken::class, VerifyCsrfToken::class])->middleware('throttle:12,1,iq-support-submission');

Route::get('/iq/checkout/return', [IqCheckoutController::class, 'hostedReturn'])
    ->withoutMiddleware([CaptureVisitorAttribution::class])->name('iq.checkout.return');

Route::prefix('/api/commercial/v1/checkout')->withoutMiddleware([
    CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
    ValidateCsrfToken::class, VerifyCsrfToken::class,
])->middleware('throttle:20,1,iq-checkout')->group(function (): void {
    Route::post('quotes', [IqCheckoutController::class, 'quote']);
    Route::post('quotes/{id}/session', [IqCheckoutController::class, 'start'])->whereUuid('id');
    Route::get('operations/{id}', [IqCheckoutController::class, 'status'])->whereUuid('id');
});

Route::prefix('/api/commercial/v1')->withoutMiddleware([
    CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
    ValidateCsrfToken::class, VerifyCsrfToken::class,
])->middleware('throttle:20,1,iq-archive')->group(function (): void {
    Route::get('releases', [IqSandboxArchiveController::class, 'index']);
    Route::post('releases/{releaseId}/download', [IqSandboxArchiveController::class, 'authorizeDownload']);
    Route::get('downloads/{grant}', [IqSandboxArchiveController::class, 'deliver'])
        ->where('grant', '[a-f0-9]{64}')->name('commercial.archive.deliver');
});

Route::delete('/api/commercial/v1/installations/{id}/credentials', [IqInstallationEnrollmentController::class, 'revokeForTenant'])
    ->whereUuid('id')->withoutMiddleware([CaptureVisitorAttribution::class, StartSession::class, ShareErrorsFromSession::class,
        ValidateCsrfToken::class, VerifyCsrfToken::class])->middleware('throttle:15,1,iq-remote-revocation');

Route::get('/dashboard', DashboardController::class)
    ->middleware(['auth', EnsureEmailVerifiedOrInGracePeriod::class, EnsureTenantBillingAccess::class])
    ->name('dashboard');

Route::middleware(['auth', EnsureEmailVerifiedOrInGracePeriod::class])->group(function () {
    Route::delete('/email-verification-grace-banner', [EmailVerificationGraceBannerController::class, 'destroy'])
        ->name('verification.grace-banner.destroy');
    Route::post('/billing/checkout', [BillingCheckoutController::class, 'store'])
        ->name('billing.checkout.store');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/admin', AdminHubController::class)->name('admin.index');
});

Route::middleware(['auth', EnsureEmailVerifiedOrInGracePeriod::class, EnsureTenantBillingAccess::class])->group(function () {
    Route::get('/navigation/state', NavigationStateController::class)
        ->name('navigation.state');

    Route::get('/inventory/counts', [InventoryCountController::class, 'index'])
        ->name('inventory.counts.index');
    Route::get('/manufacturing/inventory-counts', [InventoryCountController::class, 'index']);
    Route::get('/inventory/counts/list', [InventoryCountController::class, 'list'])
        ->name('inventory.counts.list');
    Route::get('/manufacturing/inventory-counts/list', [InventoryCountController::class, 'list']);
    Route::post('/inventory/counts', [InventoryCountController::class, 'store'])
        ->name('inventory.counts.store');
    Route::post('/manufacturing/inventory-counts', [InventoryCountController::class, 'store']);
    Route::get('/inventory/counts/{inventoryCount}', [InventoryCountController::class, 'show'])
        ->name('inventory.counts.show');
    Route::get('/manufacturing/inventory-counts/{inventoryCount}', [InventoryCountController::class, 'show']);
    Route::patch('/inventory/counts/{inventoryCount}', [InventoryCountController::class, 'update'])
        ->name('inventory.counts.update');
    Route::patch('/manufacturing/inventory-counts/{inventoryCount}', [InventoryCountController::class, 'update']);
    Route::delete('/inventory/counts/{inventoryCount}', [InventoryCountController::class, 'destroy'])
        ->name('inventory.counts.destroy');
    Route::delete('/manufacturing/inventory-counts/{inventoryCount}', [InventoryCountController::class, 'destroy']);
    Route::post('/inventory/counts/{inventoryCount}/submit', [InventoryCountController::class, 'submit'])
        ->name('inventory.counts.submit');
    Route::post('/manufacturing/inventory-counts/{inventoryCount}/submit', [InventoryCountController::class, 'submit']);
    Route::post('/inventory/counts/{inventoryCount}/advance', [InventoryCountController::class, 'advance'])
        ->name('inventory.counts.advance');
    Route::post('/manufacturing/inventory-counts/{inventoryCount}/advance', [InventoryCountController::class, 'advance']);
    Route::post('/inventory/counts/{inventoryCount}/previous', [InventoryCountController::class, 'previous'])
        ->name('inventory.counts.previous');
    Route::post('/manufacturing/inventory-counts/{inventoryCount}/previous', [InventoryCountController::class, 'previous']);
    Route::post('/inventory/counts/{inventoryCount}/post', [InventoryCountController::class, 'post'])
        ->name('inventory.counts.post');
    Route::post('/manufacturing/inventory-counts/{inventoryCount}/post', [InventoryCountController::class, 'post']);

    Route::get('/inventory/counts/{inventoryCount}/lines', [InventoryCountController::class, 'listLines'])
        ->name('inventory.counts.lines.index');
    Route::get('/manufacturing/inventory-counts/{inventoryCount}/lines', [InventoryCountController::class, 'listLines']);
    Route::get('/inventory/counts/{inventoryCount}/tasks', [InventoryCountController::class, 'listTasks'])
        ->name('inventory.counts.tasks.index');
    Route::get('/manufacturing/inventory-counts/{inventoryCount}/tasks', [InventoryCountController::class, 'listTasks']);
    Route::get('/inventory/counts/{inventoryCount}/notes', [NoteController::class, 'inventoryCountIndex'])
        ->name('inventory.counts.notes.index');
    Route::post('/inventory/counts/{inventoryCount}/notes', [NoteController::class, 'inventoryCountStore'])
        ->name('inventory.counts.notes.store');
    Route::post('/inventory/counts/{inventoryCount}/lines', [InventoryCountController::class, 'storeLine'])
        ->name('inventory.counts.lines.store');
    Route::post('/manufacturing/inventory-counts/{inventoryCount}/lines', [InventoryCountController::class, 'storeLine']);
    Route::patch('/inventory/counts/{inventoryCount}/lines/{line}', [InventoryCountController::class, 'updateLine'])
        ->name('inventory.counts.lines.update');
    Route::patch('/manufacturing/inventory-counts/{inventoryCount}/lines/{line}', [InventoryCountController::class, 'updateLine']);
    Route::delete('/inventory/counts/{inventoryCount}/lines/{line}', [InventoryCountController::class, 'destroyLine'])
        ->name('inventory.counts.lines.destroy');
    Route::delete('/manufacturing/inventory-counts/{inventoryCount}/lines/{line}', [InventoryCountController::class, 'destroyLine']);

    Route::get('/materials', [MaterialController::class, 'index'])->name('materials.index');
    Route::get('/materials/list', [MaterialController::class, 'list'])->name('materials.list');
    Route::post('/materials', [ItemController::class, 'store'])->name('materials.store');
    Route::patch('/materials/{item}', [ItemController::class, 'update'])->name('materials.update');
    Route::delete('/materials/{item}', [ItemController::class, 'destroy'])->name('materials.destroy');
    Route::get('/materials/{item}/supplier-packages', [MaterialSupplierPackageController::class, 'index'])
        ->name('materials.supplier-packages.index');
    Route::get('/materials/{item}/purchase-orders', [MaterialPurchaseOrderController::class, 'index'])
        ->name('materials.purchase-orders.index');
    Route::get('/materials/{item}/recipes', [RecipeController::class, 'listForMaterial'])
        ->name('materials.recipes.index');
    Route::get('/materials/{item}/inventory-counts', [ItemController::class, 'listInventoryCounts'])
        ->name('materials.inventory-counts.index');
    Route::get('/materials/{item}/stock-moves', [ItemController::class, 'listStockMoves'])
        ->name('materials.stock-moves.index');
    Route::get('/materials/{item}/make-orders', [MakeOrderController::class, 'listForMaterial'])
        ->name('materials.make-orders.index');
    Route::post('/materials/{item}/purchase-orders', [MaterialDraftPurchaseOrderController::class, 'store'])
        ->name('materials.purchase-orders.store');
    Route::post('/materials/{item}/supplier-packages', [MaterialSupplierPackageController::class, 'store'])
        ->name('materials.supplier-packages.store');
    Route::post('/materials/{item}/inventory-counts', [ItemController::class, 'storeInventoryCount'])
        ->name('materials.inventory-counts.store');
    Route::patch('/materials/{item}/supplier-packages/{option}', [MaterialSupplierPackageController::class, 'update'])
        ->name('materials.supplier-packages.update');
    Route::delete('/materials/{item}/supplier-packages/{option}', [MaterialSupplierPackageController::class, 'destroy'])
        ->name('materials.supplier-packages.destroy');
    Route::get('/materials/uom-categories', [UomCategoryController::class, 'index'])
        ->name('materials.uom-categories.index');
    Route::get('/manufacturing/uom-categories', [UomCategoryController::class, 'index']);
    Route::post('/materials/uom-categories', [UomCategoryController::class, 'store'])
        ->name('materials.uom-categories.store');
    Route::post('/manufacturing/uom-categories', [UomCategoryController::class, 'store']);
    Route::patch('/materials/uom-categories/{uomCategory}', [UomCategoryController::class, 'update'])
        ->name('materials.uom-categories.update');
    Route::patch('/manufacturing/uom-categories/{uomCategory}', [UomCategoryController::class, 'update']);
    Route::delete('/materials/uom-categories/{uomCategory}', [UomCategoryController::class, 'destroy'])
        ->name('materials.uom-categories.destroy');
    Route::delete('/manufacturing/uom-categories/{uomCategory}', [UomCategoryController::class, 'destroy']);
    Route::get('/materials/{item}/payload', [ItemController::class, 'showPayload'])
        ->name('materials.show.payload');
    Route::get('/materials/{item}', [ItemController::class, 'show'])
        ->name('materials.show');

    Route::get('/manufacturing/uoms', [UomController::class, 'index'])
        ->name('manufacturing.uoms.index');
    Route::post('/manufacturing/uoms', [UomController::class, 'store'])
        ->name('manufacturing.uoms.store');
    Route::patch('/manufacturing/uoms/{uom}', [UomController::class, 'update'])
        ->name('manufacturing.uoms.update');
    Route::delete('/manufacturing/uoms/{uom}', [UomController::class, 'destroy'])
        ->name('manufacturing.uoms.destroy');
    Route::get('/manufacturing/uom-conversions', [UomConversionController::class, 'index'])
        ->name('manufacturing.uom-conversions.index');
    Route::post('/manufacturing/uom-conversions', [UomConversionController::class, 'store'])
        ->name('manufacturing.uom-conversions.store');
    Route::patch('/manufacturing/uom-conversions/{conversion}', [UomConversionController::class, 'update'])
        ->name('manufacturing.uom-conversions.update');
    Route::delete('/manufacturing/uom-conversions/{conversion}', [UomConversionController::class, 'destroy'])
        ->name('manufacturing.uom-conversions.destroy');
    Route::post('/manufacturing/uom-conversions/resolve', [UomConversionController::class, 'resolve'])
        ->name('manufacturing.uom-conversions.resolve');
    Route::post('/manufacturing/uom-conversions/items', [UomConversionController::class, 'storeItem'])
        ->name('manufacturing.uom-conversions.items.store');
    Route::patch('/manufacturing/uom-conversions/items/{itemConversion}', [UomConversionController::class, 'updateItem'])
        ->name('manufacturing.uom-conversions.items.update');
    Route::delete('/manufacturing/uom-conversions/items/{itemConversion}', [UomConversionController::class, 'destroyItem'])
        ->name('manufacturing.uom-conversions.items.destroy');
    Route::get('/manufacturing/recipes', [RecipeController::class, 'index'])
        ->name('manufacturing.recipes.index');
    Route::get('/manufacturing/recipes/list', [RecipeController::class, 'list'])
        ->name('manufacturing.recipes.list');
    Route::get('/manufacturing/recipes/{recipe}/versions/list', [RecipeController::class, 'listVersions'])
        ->name('manufacturing.recipes.versions.index');
    Route::get('/manufacturing/recipes/{recipe}/make-orders', [MakeOrderController::class, 'listForRecipe'])
        ->name('manufacturing.recipes.make-orders.index');
    Route::post('/manufacturing/recipes/{recipe}/make-orders', [MakeOrderController::class, 'storeForRecipe'])
        ->name('manufacturing.recipes.make-orders.store');
    Route::get('/manufacturing/recipes/{recipe}', [RecipeController::class, 'show'])
        ->name('manufacturing.recipes.show');
    Route::post('/manufacturing/recipes', [RecipeController::class, 'store'])
        ->name('manufacturing.recipes.store');
    Route::patch('/manufacturing/recipes/{recipe}', [RecipeController::class, 'update'])
        ->name('manufacturing.recipes.update');
    Route::delete('/manufacturing/recipes/{recipe}', [RecipeController::class, 'destroy'])
        ->name('manufacturing.recipes.destroy');
    Route::post('/manufacturing/recipes/{recipe}/versions', [RecipeController::class, 'storeVersion'])
        ->name('manufacturing.recipes.versions.store');
    Route::patch('/manufacturing/recipes/{recipe}/versions/{version}', [RecipeController::class, 'updateVersion'])
        ->name('manufacturing.recipes.versions.update');
    Route::delete('/manufacturing/recipes/{recipe}/versions/{version}', [RecipeController::class, 'destroyVersion'])
        ->name('manufacturing.recipes.versions.destroy');
    Route::post('/manufacturing/recipes/{recipe}/versions/{version}/checkout', [RecipeController::class, 'checkoutVersion'])
        ->name('manufacturing.recipes.versions.checkout');
    Route::post('/manufacturing/recipes/{recipe}/versions/{version}/check-in', [RecipeController::class, 'checkInVersion'])
        ->name('manufacturing.recipes.versions.check-in');
    Route::patch('/manufacturing/recipes/{recipe}/versions/{version}/publish', [RecipeController::class, 'publishVersion'])
        ->name('manufacturing.recipes.versions.publish');
    Route::patch('/manufacturing/recipes/{recipe}/versions/{version}/approve', [RecipeController::class, 'publishVersion'])
        ->name('manufacturing.recipes.versions.approve');
    Route::post('/manufacturing/recipes/{recipe}/versions/{version}/duplicate', [RecipeController::class, 'duplicateVersion'])
        ->name('manufacturing.recipes.versions.duplicate');
    Route::patch('/manufacturing/recipes/{recipe}/versions/{version}/archive', [RecipeController::class, 'archiveVersion'])
        ->name('manufacturing.recipes.versions.archive');
    Route::post('/manufacturing/recipes/{recipe}/versions/{version}/ingredients', [RecipeController::class, 'storeIngredient'])
        ->name('manufacturing.recipes.ingredients.store');
    Route::patch('/manufacturing/recipes/{recipe}/versions/{version}/ingredients/{line}', [RecipeController::class, 'updateIngredient'])
        ->name('manufacturing.recipes.ingredients.update');
    Route::delete('/manufacturing/recipes/{recipe}/versions/{version}/ingredients/{line}', [RecipeController::class, 'destroyIngredient'])
        ->name('manufacturing.recipes.ingredients.destroy');
    Route::post('/manufacturing/recipes/{recipe}/lines', [RecipeController::class, 'storeLine'])
        ->name('manufacturing.recipes.lines.store');
    Route::patch('/manufacturing/recipes/{recipe}/lines/{line}', [RecipeController::class, 'updateLine'])
        ->name('manufacturing.recipes.lines.update');
    Route::delete('/manufacturing/recipes/{recipe}/lines/{line}', [RecipeController::class, 'destroyLine'])
        ->name('manufacturing.recipes.lines.destroy');

    Route::get('/manufacturing/make-orders', [MakeOrderController::class, 'index'])
        ->name('manufacturing.make-orders.index');
    Route::get('/manufacturing/make-orders/list', [MakeOrderController::class, 'list'])
        ->name('manufacturing.make-orders.list');
    Route::get('/manufacturing/make-orders/{makeOrder}', [MakeOrderController::class, 'show'])
        ->name('manufacturing.make-orders.show');
    Route::post('/manufacturing/make-orders', [MakeOrderController::class, 'store'])
        ->name('manufacturing.make-orders.store');
    Route::patch('/manufacturing/make-orders/{makeOrder}', [MakeOrderController::class, 'update'])
        ->name('manufacturing.make-orders.update');
    Route::patch('/manufacturing/make-orders/{makeOrder}/details', [MakeOrderController::class, 'updateDetailsQuantities'])
        ->name('manufacturing.make-orders.details.update');
    Route::patch('/manufacturing/make-orders/{makeOrder}/due-date', [MakeOrderController::class, 'updateDueDate'])
        ->name('manufacturing.make-orders.due-date.update');
    Route::patch('/manufacturing/make-orders/{makeOrder}/assignment', [MakeOrderController::class, 'updateAssignment'])
        ->name('manufacturing.make-orders.assignment.update');
    Route::patch('/manufacturing/make-orders/{makeOrder}/workflow-stage', [MakeOrderController::class, 'updateWorkflowStage'])
        ->name('manufacturing.make-orders.workflow-stage.update');
    Route::delete('/manufacturing/make-orders/{makeOrder}', [MakeOrderController::class, 'destroy'])
        ->name('manufacturing.make-orders.destroy');
    Route::post('/manufacturing/make-orders/{makeOrder}/lines', [MakeOrderController::class, 'storeLine'])
        ->name('manufacturing.make-orders.lines.store');
    Route::patch('/manufacturing/make-orders/{makeOrder}/lines/{line}', [MakeOrderController::class, 'updateLine'])
        ->name('manufacturing.make-orders.lines.update');
    Route::delete('/manufacturing/make-orders/{makeOrder}/lines/{line}', [MakeOrderController::class, 'destroyLine'])
        ->name('manufacturing.make-orders.lines.destroy');
    Route::post('/manufacturing/make-orders/{makeOrder}/schedule', [MakeOrderController::class, 'schedule'])
        ->name('manufacturing.make-orders.schedule');
    Route::post('/manufacturing/make-orders/{makeOrder}/make', [MakeOrderController::class, 'make'])
        ->name('manufacturing.make-orders.make');
    Route::get('/manufacturing/make-orders/{makeOrder}/notes', [NoteController::class, 'makeOrderIndex'])
        ->name('manufacturing.make-orders.notes.index');
    Route::post('/manufacturing/make-orders/{makeOrder}/notes', [NoteController::class, 'makeOrderStore'])
        ->name('manufacturing.make-orders.notes.store');

    Route::get('/purchasing/suppliers', [SupplierController::class, 'index'])
        ->name('purchasing.suppliers.index');
    Route::get('/purchasing/suppliers/list', [SupplierController::class, 'list'])
        ->name('purchasing.suppliers.list');
    Route::post('/purchasing/suppliers', [SupplierController::class, 'store'])
        ->name('purchasing.suppliers.store');
    Route::get('/purchasing/suppliers/{supplier}/payload', [SupplierController::class, 'showPayload'])
        ->name('purchasing.suppliers.show.payload');
    Route::get('/purchasing/suppliers/{supplier}', [SupplierController::class, 'show'])
        ->name('purchasing.suppliers.show');
    Route::patch('/purchasing/suppliers/{supplier}', [SupplierController::class, 'update'])
        ->name('purchasing.suppliers.update');
    Route::delete('/purchasing/suppliers/{supplier}', [SupplierController::class, 'destroy'])
        ->name('purchasing.suppliers.destroy');
    Route::get('/purchasing/suppliers/{supplier}/purchase-orders', [SupplierPurchaseOrderController::class, 'index'])
        ->name('purchasing.suppliers.purchase-orders.index');
    Route::get('/purchasing/suppliers/{supplier}/purchase-options', [SupplierPurchaseOptionController::class, 'index'])
        ->name('purchasing.suppliers.purchase-options.index');
    Route::post('/purchasing/suppliers/{supplier}/purchase-options', [SupplierPurchaseOptionController::class, 'store'])
        ->name('purchasing.suppliers.purchase-options.store');
    Route::patch('/purchasing/suppliers/{supplier}/purchase-options/{option}', [SupplierPurchaseOptionController::class, 'update'])
        ->name('purchasing.suppliers.purchase-options.update');
    Route::delete('/purchasing/suppliers/{supplier}/purchase-options/{option}', [SupplierPurchaseOptionController::class, 'destroy'])
        ->name('purchasing.suppliers.purchase-options.destroy');
    Route::post('/purchasing/purchase-options/{option}/prices', [ItemPurchaseOptionPriceController::class, 'store'])
        ->name('purchasing.purchase-options.prices.store');

    Route::get('/purchasing/orders', [PurchaseOrderController::class, 'index'])
        ->name('purchasing.orders.index');
    Route::get('/purchasing/orders/list', [PurchaseOrderController::class, 'list'])
        ->name('purchasing.orders.list');
    Route::post('/purchasing/orders', [PurchaseOrderController::class, 'store'])
        ->name('purchasing.orders.store');
    Route::get('/purchasing/orders/{purchaseOrder}', [PurchaseOrderController::class, 'show'])
        ->name('purchasing.orders.show');
    Route::patch('/purchasing/orders/{purchaseOrder}', [PurchaseOrderController::class, 'update'])
        ->name('purchasing.orders.update');
    Route::put('/purchasing/orders/{purchaseOrder}', [PurchaseOrderController::class, 'update']);
    Route::delete('/purchasing/orders/{purchaseOrderId}', [PurchaseOrderController::class, 'destroy'])
        ->name('purchasing.orders.destroy');
    Route::patch('/purchasing/orders/{purchaseOrder}/status', [PurchaseOrderStatusController::class, 'update'])
        ->name('purchasing.orders.status.update');
    Route::post('/purchasing/orders/{purchaseOrder}/workflow/complete', [PurchaseOrderWorkflowController::class, 'complete'])
        ->name('purchasing.orders.workflow.complete');
    Route::post('/purchasing/orders/{purchaseOrder}/workflow/cancel', [PurchaseOrderWorkflowController::class, 'cancel'])
        ->name('purchasing.orders.workflow.cancel');
    Route::post('/purchasing/orders/{purchaseOrder}/receipts', [PurchaseOrderReceiptController::class, 'store'])
        ->name('purchasing.orders.receipts.store');
    Route::post('/purchasing/orders/{purchaseOrder}/short-closures', [PurchaseOrderShortClosureController::class, 'store'])
        ->name('purchasing.orders.short-closures.store');
    Route::get('/purchasing/orders/{purchaseOrder}/notes', [NoteController::class, 'purchaseOrderIndex'])
        ->name('purchasing.orders.notes.index');
    Route::post('/purchasing/orders/{purchaseOrder}/notes', [NoteController::class, 'purchaseOrderStore'])
        ->name('purchasing.orders.notes.store');

    Route::post('/purchasing/orders/{purchaseOrderId}/lines', [PurchaseOrderLineController::class, 'store'])
        ->name('purchasing.orders.lines.store');
    Route::patch('/purchasing/orders/{purchaseOrder}/lines/{line}', [PurchaseOrderLineController::class, 'update'])
        ->name('purchasing.orders.lines.update');
    Route::delete('/purchasing/orders/{purchaseOrderId}/lines/{lineId}', [PurchaseOrderLineController::class, 'destroy'])
        ->name('purchasing.orders.lines.destroy');

    Route::get('/sales/customers', [CustomerController::class, 'index'])
        ->name('sales.customers.index');
    Route::get('/sales/customers/list', [CustomerController::class, 'list'])
        ->name('sales.customers.list');
    Route::get('/sales/customers/export', [CustomerController::class, 'export'])
        ->name('sales.customers.export');
    Route::post('/sales/customers/import-preview', [CustomerController::class, 'previewImport'])
        ->name('sales.customers.import.preview');
    Route::post('/sales/customers/imports', [CustomerController::class, 'storeImport'])
        ->name('sales.customers.import.store');
    Route::get('/sales/customers/{customer}/payload', [CustomerController::class, 'showPayload'])
        ->name('sales.customers.show.payload');
    Route::get('/sales/customers/{customer}', [CustomerController::class, 'show'])
        ->name('sales.customers.show');
    Route::post('/sales/customers', [CustomerController::class, 'store'])
        ->name('sales.customers.store');
    Route::patch('/sales/customers/{customer}', [CustomerController::class, 'update'])
        ->name('sales.customers.update');
    Route::delete('/sales/customers/{customer}', [CustomerController::class, 'destroy'])
        ->name('sales.customers.destroy');
    Route::post('/sales/customers/{customer}/contacts', [CustomerContactController::class, 'store'])
        ->name('sales.customers.contacts.store');
    Route::patch('/sales/customers/{customer}/contacts/{contact}', [CustomerContactController::class, 'update'])
        ->name('sales.customers.contacts.update');
    Route::delete('/sales/customers/{customer}/contacts/{contact}', [CustomerContactController::class, 'destroy'])
        ->name('sales.customers.contacts.destroy');
    Route::patch('/sales/customers/{customer}/contacts/{contact}/primary', [CustomerContactController::class, 'setPrimary'])
        ->name('sales.customers.contacts.primary.update');

    Route::get('/sales/orders', [SalesOrderController::class, 'index'])
        ->name('sales.orders.index');
    Route::get('/sales/orders/list', [SalesOrderController::class, 'list'])
        ->name('sales.orders.list');
    Route::get('/sales/orders/export', [SalesOrderController::class, 'export'])
        ->name('sales.orders.export');
    Route::post('/sales/orders/import-preview', [SalesOrderController::class, 'previewImport'])
        ->name('sales.orders.import.preview');
    Route::post('/sales/orders/imports', [SalesOrderController::class, 'storeImport'])
        ->name('sales.orders.import.store');
    Route::post('/sales/orders', [SalesOrderController::class, 'store'])
        ->name('sales.orders.store');
    Route::get('/sales/orders/{salesOrder}', [SalesOrderController::class, 'show'])
        ->name('sales.orders.show');
    Route::get('/sales/orders/{salesOrder}/payload', [SalesOrderController::class, 'showPayload'])
        ->name('sales.orders.show.payload');
    Route::patch('/sales/orders/{salesOrder}', [SalesOrderController::class, 'update'])
        ->name('sales.orders.update');
    Route::patch('/sales/orders/{salesOrder}/status', [SalesOrderStatusController::class, 'update'])
        ->name('sales.orders.status.update');
    Route::delete('/sales/orders/{salesOrder}', [SalesOrderController::class, 'destroy'])
        ->name('sales.orders.destroy');
    Route::get('/sales/orders/{salesOrder}/notes', [NoteController::class, 'salesOrderIndex'])
        ->name('sales.orders.notes.index');
    Route::post('/sales/orders/{salesOrder}/notes', [NoteController::class, 'salesOrderStore'])
        ->name('sales.orders.notes.store');
    Route::post('/sales/orders/{salesOrder}/lines', [SalesOrderLineController::class, 'store'])
        ->name('sales.orders.lines.store');
    Route::patch('/sales/orders/{salesOrder}/lines/{line}', [SalesOrderLineController::class, 'update'])
        ->name('sales.orders.lines.update');
    Route::delete('/sales/orders/{salesOrder}/lines/{line}', [SalesOrderLineController::class, 'destroy'])
        ->name('sales.orders.lines.destroy');

    Route::get('/sales/products', [SalesProductController::class, 'index'])
        ->name('sales.products.index');
    Route::get('/sales/products/list', [SalesProductController::class, 'list'])
        ->name('sales.products.list');
    Route::get('/sales/products/export', [SalesProductController::class, 'export'])
        ->name('sales.products.export');
    Route::post('/sales/products', [SalesProductController::class, 'store'])
        ->name('sales.products.store');
    Route::patch('/sales/products/{item}', [SalesProductController::class, 'update'])
        ->name('sales.products.update');
    Route::post('/sales/products/import-preview', [SalesProductController::class, 'preview'])
        ->name('sales.products.import.preview');
    Route::post('/sales/products/imports', [SalesProductController::class, 'storeImport'])
        ->name('sales.products.import.store');

    Route::post('/admin/workflows/stages', [WorkflowStageController::class, 'store'])
        ->name('admin.workflows.stages.store');
    Route::patch('/admin/workflows/stages/{workflowStage}', [WorkflowStageController::class, 'update'])
        ->name('admin.workflows.stages.update');
    Route::delete('/admin/workflows/stages/{workflowStage}', [WorkflowStageController::class, 'destroy'])
        ->name('admin.workflows.stages.destroy');
    Route::post('/admin/workflows/stages/reorder', [WorkflowStageController::class, 'reorder'])
        ->name('admin.workflows.stages.reorder');
    Route::post('/admin/workflows/task-templates', [WorkflowTaskTemplateController::class, 'store'])
        ->name('admin.workflows.task-templates.store');
    Route::patch('/admin/workflows/task-templates/{workflowTaskTemplate}', [WorkflowTaskTemplateController::class, 'update'])
        ->name('admin.workflows.task-templates.update');
    Route::post('/admin/workflows/task-templates/reorder', [WorkflowTaskTemplateController::class, 'reorder'])
        ->name('admin.workflows.task-templates.reorder');
    Route::patch('/tasks/{task}/complete', [TaskCompletionController::class, 'update'])
        ->name('tasks.complete');
    Route::post('/tasks', [TaskController::class, 'store'])
        ->name('tasks.store');

    Route::get('/admin/users', [UserManagementController::class, 'index'])
        ->name('admin.users.index');
    Route::get('/admin/marketing', MarketingController::class)
        ->name('admin.marketing.index');
    Route::get('/admin/marketing/search-console', [MarketingController::class, 'searchConsoleData'])
        ->name('admin.marketing.search-console.data');
    Route::get('/admin/users/list', [UserManagementController::class, 'list'])
        ->name('admin.users.list');
    Route::post('/admin/users/invitations', [UserManagementController::class, 'storeInvitation'])
        ->name('admin.users.invitations.store');
    Route::post('/admin/users/invitations/{invitation}/resend', [UserManagementController::class, 'resendInvitation'])
        ->name('admin.users.invitations.resend');
    Route::delete('/admin/users/invitations/{invitation}', [UserManagementController::class, 'revokeInvitation'])
        ->name('admin.users.invitations.revoke');
    Route::get('/admin/users/invitations/{invitation}', [UserManagementController::class, 'showInvitation'])
        ->name('admin.users.invitations.show');

    Route::get('/profile/connectors', [ProfileConnectorController::class, 'index'])
        ->name('profile.connectors.index');
    Route::get('/profile/connectors/wordpress/pair', [ProfileConnectorController::class, 'showWordPressPairing'])
        ->name('profile.connectors.wordpress.pair');
    Route::post('/profile/connectors/wordpress/pair', [ProfileConnectorController::class, 'approveWordPressPairing'])
        ->name('profile.connectors.wordpress.pair.approve');
    Route::post('/profile/connectors/woocommerce', [ProfileConnectorController::class, 'storeWooCommerce'])
        ->name('profile.connectors.woocommerce.store');
    Route::delete('/profile/connectors/woocommerce', [ProfileConnectorController::class, 'destroyWooCommerce'])
        ->name('profile.connectors.woocommerce.destroy');
    Route::get('/profile/connectors/woocommerce/plugin/download', [ProfileConnectorController::class, 'downloadWooCommercePlugin'])
        ->name('profile.connectors.woocommerce.plugin.download');
    Route::delete('/profile/connectors/wordpress-plugin', [ProfileConnectorController::class, 'destroyWordPressPluginConnection'])
        ->name('profile.connectors.wordpress-plugin.destroy');
    Route::get('/integrations/google/search-console/connect', [ProfileConnectorController::class, 'connectGoogleSearchConsole'])
        ->name('profile.connectors.google-search-console.connect');
    Route::get('/integrations/google/search-console/callback', [ProfileConnectorController::class, 'callbackGoogleSearchConsole'])
        ->name('profile.connectors.google-search-console.callback');
    Route::delete('/profile/connectors/google-search-console', [ProfileConnectorController::class, 'destroyGoogleSearchConsole'])
        ->name('profile.connectors.google-search-console.destroy');
    Route::patch('/profile/connectors/google-search-console/refresh', [ProfileConnectorController::class, 'refreshGoogleSearchConsole'])
        ->name('profile.connectors.google-search-console.refresh');
    Route::get('/profile/connectors/google-search-console/performance', [ProfileConnectorController::class, 'googleSearchConsolePerformance'])
        ->name('profile.connectors.google-search-console.performance');
    Route::get('/profile/connectors/google-search-console/report', [ProfileConnectorController::class, 'downloadGoogleSearchConsoleReport'])
        ->name('profile.connectors.google-search-console.report');
    Route::post('/sales/products/import-sources/{source}/connect', [ProfileConnectorController::class, 'storeWooCommerce'])
        ->name('sales.products.import.connect');
});

require __DIR__ . '/auth.php';
