<?php
use App\Http\Controllers\Api\RefundTicketController;
use App\Http\Controllers\Api\SalonDeletionRequestController;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Customer\CustomerAuthController;
use App\Http\Controllers\Api\SuperAdmin\SuperAdminAuthController;

Route::prefix('customer')->group(function () {
    Route::post('/auth/send-otp', [CustomerAuthController::class, 'sendOtp'])->middleware('throttle:otp-send');
    Route::post('/auth/verify-otp', [CustomerAuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
    Route::post('/auth/complete-profile', [CustomerAuthController::class, 'completeProfile'])->middleware('throttle:otp-signup');
    
    // Public routes
    Route::get('/banners', [\App\Http\Controllers\Api\Customer\BannerController::class, 'index']);
    Route::get('/categories', [\App\Http\Controllers\Api\Customer\CategoryController::class, 'index']);
    // The discovery catalogue: which services a category really offers in this
    // city, and which combo packages exist. Public like /search, so a guest
    // deciding whether to install can browse before signing up.
    Route::get('/categories/{categoryId}/services', [\App\Http\Controllers\Api\Customer\DiscoveryController::class, 'servicesByCategory']);
    Route::get('/combos', [\App\Http\Controllers\Api\Customer\DiscoveryController::class, 'combos']);
    // Services and salons in one query, typo-tolerant. Public: someone
    // deciding whether to install the app should be able to look for a
    // haircut before signing up.
    Route::get('/search', [\App\Http\Controllers\Api\Customer\SearchController::class, 'index']);

    Route::get('/salons', [\App\Http\Controllers\Api\Customer\SalonController::class, 'index']);
    Route::get('/salons/{id}', [\App\Http\Controllers\Api\Customer\SalonController::class, 'show']);
    // Reading reviews needs no account — someone deciding where to book has
    // usually not signed in yet.
    Route::get('/salons/{id}/reviews', [\App\Http\Controllers\Api\Customer\ReviewController::class, 'forSalon']);

    // Protected customer routes
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [CustomerAuthController::class, 'logout']);
        Route::get('/profile', [CustomerAuthController::class, 'profile']);
        // Where the customer stands against the cancellation / no-show limits.
        Route::get('/booking-standing', [\App\Http\Controllers\Api\Customer\BookingStandingController::class, 'show']);
        Route::put('/profile/update', [CustomerAuthController::class, 'updateProfile']);
        // A new phone number is a new login, so it is verified with an OTP first.
        Route::post('/profile/phone/send-otp', [\App\Http\Controllers\Api\AccountPhoneController::class, 'sendCode'])->middleware('throttle:5,1');
        Route::post('/profile/phone/verify', [\App\Http\Controllers\Api\AccountPhoneController::class, 'confirm'])->middleware('throttle:10,1');
        // Switching market happens from the home screen, not the profile form.
        Route::put('/profile/city', [CustomerAuthController::class, 'updateCity']);
        Route::delete('/account', [CustomerAuthController::class, 'deleteAccount']);

        // The only place marketing consent can be switched on, and it is the
        // customer who switches it.
        Route::get('/marketing-preference', [\App\Http\Controllers\Api\Customer\MarketingPreferenceController::class, 'show']);
        Route::put('/marketing-preference', [\App\Http\Controllers\Api\Customer\MarketingPreferenceController::class, 'update']);
        
        // Favourites
        Route::get('/favorites', [\App\Http\Controllers\Api\Customer\FavouriteController::class, 'index']);
        Route::post('/salons/{salon_id}/favorite', [\App\Http\Controllers\Api\Customer\FavouriteController::class, 'toggle']);
        
        // Cart Routes
        Route::get('/cart', [\App\Http\Controllers\Api\Customer\CartController::class, 'getGlobalCart']);
        Route::delete('/cart', [\App\Http\Controllers\Api\Customer\CartController::class, 'clearGlobalCart']);
        Route::get('/salons/{salon_id}/cart', [\App\Http\Controllers\Api\Customer\CartController::class, 'getCart']);
        Route::post('/salons/{salon_id}/cart/items', [\App\Http\Controllers\Api\Customer\CartController::class, 'addItem']);
        Route::patch('/cart/items/{item_id}', [\App\Http\Controllers\Api\Customer\CartController::class, 'updateItemQuantity']);
        Route::delete('/cart/items/{item_id}', [\App\Http\Controllers\Api\Customer\CartController::class, 'removeItem']);
        Route::delete('/salons/{salon_id}/cart', [\App\Http\Controllers\Api\Customer\CartController::class, 'clearCart']);

        // Appointment Routes
        Route::get('/salons/{salon_id}/providers', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'getProviders']);
        Route::get('/salons/{salon_id}/availability', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'getAvailableSlots']);
        Route::post('/salons/{salon_id}/appointments/book', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'book']);
        Route::get('/appointments', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'index']);
        Route::get('/appointments/{id}', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'show']);
        Route::post('/appointments/{id}/cancel', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'cancel']);
        Route::get('/appointments/{id}/reschedule-options', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'rescheduleOptions']);
        Route::post('/appointments/{id}/reschedule', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'reschedule']);
        Route::post('/appointments/{id}/generate-qr', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'generateQr']);

        // Online booking payment, used only when a payment gateway is enabled
        // (none is today: the salon records payments instead). Appointments
        // only — salon subscriptions are paid by transfer and verified by SuperAdmin.
        Route::post('/appointments/{id}/payment/confirm', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'confirmPayment']);
        Route::post('/appointments/{id}/payment/abandon', [\App\Http\Controllers\Api\Customer\AppointmentController::class, 'abandonPayment']);

        // Rating a visit, and reporting one. The app asks for /reviews/pending
        // on opening — anything it returns becomes the rating prompt.
        Route::get('/reviews/pending', [\App\Http\Controllers\Api\Customer\ReviewController::class, 'pending']);
        Route::post('/appointments/{id}/review', [\App\Http\Controllers\Api\Customer\ReviewController::class, 'store']);
        Route::post('/appointments/{id}/complaint', [\App\Http\Controllers\Api\Customer\ReviewController::class, 'storeComplaint']);
        Route::get('/refund-tickets', [RefundTicketController::class, 'index'])->name('refund.customer.index');
        Route::get('/appointments/{id}/refund-ticket', [RefundTicketController::class, 'show'])->whereUuid('id')->name('refund.customer.show');
        Route::post('/appointments/{id}/refund-ticket', [RefundTicketController::class, 'store'])->whereUuid('id')->middleware('throttle:20,1')->name('refund.customer.store');
        Route::post('/appointments/{id}/refund-ticket/reply', [RefundTicketController::class, 'reply'])->whereUuid('id')->middleware('throttle:30,1')->name('refund.customer.reply');

        // In-app notification inbox
        Route::get('/notifications', [\App\Http\Controllers\Api\Customer\NotificationController::class, 'index']);
        Route::post('/notifications/read-all', [\App\Http\Controllers\Api\Customer\NotificationController::class, 'markAllRead']);
        Route::post('/notifications/{id}/read', [\App\Http\Controllers\Api\Customer\NotificationController::class, 'markRead']);
        Route::post('/notifications/delete', [\App\Http\Controllers\Api\Customer\NotificationController::class, 'destroyMany']);
        Route::delete('/notifications/{id}', [\App\Http\Controllers\Api\Customer\NotificationController::class, 'destroy']);

        // Push notification devices. register/unregister are the two the app
        // calls on launch and sign-out; activity is the cheap "still here" on
        // open, and the index is for a settings screen that shows what this
        // account has registered.
        Route::get('/devices', [\App\Http\Controllers\Api\Customer\DeviceController::class, 'index']);
        Route::post('/devices/register', [\App\Http\Controllers\Api\Customer\DeviceController::class, 'register']);
        Route::post('/devices/unregister', [\App\Http\Controllers\Api\Customer\DeviceController::class, 'unregister']);
        Route::post('/devices/activity', [\App\Http\Controllers\Api\Customer\DeviceController::class, 'activity']);

        // Per-user notification preferences. This is what the app's existing
        // Push Notifications switch now talks to instead of SharedPreferences.
        Route::post('/notifications/{id}/engage', [\App\Http\Controllers\Api\SuperAdmin\NoticeCenterController::class, 'engage']);
        Route::get('/notifications/preferences', [\App\Http\Controllers\Api\Customer\NotificationPreferenceController::class, 'show']);
        Route::put('/notifications/preferences', [\App\Http\Controllers\Api\Customer\NotificationPreferenceController::class, 'update']);
    });
});

// Public global routes
Route::get('/cities', [\App\Http\Controllers\Api\CityController::class, 'index']);
Route::get('/cities/nearest', [\App\Http\Controllers\Api\CityController::class, 'nearest']);
// Localities inside a city. Public, because every form that asks for an address
// needs it and most of them run before anybody has signed in.
Route::get('/cities/{cityId}/sub-areas', [\App\Http\Controllers\Api\CityController::class, 'subAreas']);
Route::post('/enquiries', [\App\Http\Controllers\Api\PublicEnquiryController::class, 'store']);
Route::get('/public/contact-details', fn () => response()->json(
    \App\Models\PlatformPolicySetting::publicContactDetails()
));

// The printable invoice. Unauthenticated on purpose and protected by a
// signature instead: the customer opens it in a WebView, which cannot send a
// bearer token, and putting the token in the URL would leak it. The signature
// proves we minted this link for this invoice, and the `expires` parameter
// stops a forwarded one working indefinitely.
Route::get('/invoices/{invoice}', [\App\Http\Controllers\InvoiceController::class, 'show'])
    ->middleware('signed')
    ->name('invoices.show');

// The settlement statement BookALook issues to a salon owner when a week's or a
// month's money is paid out. Signed on exactly the same terms as the customer
// invoice above, and for the same reason: the owner opens it in the phone's
// browser, which cannot present a bearer token.
Route::get('/settlement-invoices/{invoice}', [\App\Http\Controllers\SettlementInvoiceController::class, 'show'])
    ->middleware('signed')
    ->name('settlement-invoices.show');

// Meta calls these. Unauthenticated by necessity — the verify token proves the
// subscription and X-Hub-Signature-256 proves every payload after it.
Route::get('/whatsapp/webhook', [\App\Http\Controllers\Api\WhatsAppWebhookController::class, 'verify']);
Route::post('/whatsapp/webhook', [\App\Http\Controllers\Api\WhatsAppWebhookController::class, 'handle']);

// Razorpay calls this when a customer's payment is captured. Unauthenticated by
// necessity; X-Razorpay-Signature proves every payload.
Route::post('/payments/razorpay/webhook', [\App\Http\Controllers\Api\RazorpayWebhookController::class, 'handle'])
    ->middleware('throttle:120,1');

// What a scanned salon QR code resolves to. Open to anyone: the person holding
// the phone has no account yet, which is the whole point of the poster.
Route::get('/public/salons/{slug}', [\App\Http\Controllers\Api\PublicSalonController::class, 'show']);
Route::get('/public/app-links', [\App\Http\Controllers\Api\PublicSalonController::class, 'appLinks']);

// App version & update policy (public unauthenticated endpoint for Customer & Partner apps)
Route::get('/app-version/{app}', [\App\Http\Controllers\Api\AppVersionController::class, 'show']);

// Subscription plans catalogue for registration preferences & onboarding (public)
Route::get('/public/subscription-plans', [\App\Http\Controllers\Api\Partner\PartnerSubscriptionController::class, 'getPlans']);

Route::prefix('superadmin')->group(function () {
    Route::post('/auth/login', [SuperAdminAuthController::class, 'login'])->middleware('throttle:admin-login');

    // Everything below is SuperAdmin only. These were open to anyone while the
    // dashboard was being built; real salons, payouts and customer contact
    // details sit behind them, so they now need a SuperAdmin sign-in.
    Route::middleware(['auth:sanctum', 'superadmin'])->group(function () {
        // Salon Approval Queue API (Unprotected for now to ease frontend testing)
        Route::get('/salons/pending', [\App\Http\Controllers\Admin\SalonApprovalController::class, 'index']);
        Route::get('/salons/pending/{id}', [\App\Http\Controllers\Admin\SalonApprovalController::class, 'show']);
        Route::post('/salons/{id}/approve', [\App\Http\Controllers\Admin\SalonApprovalController::class, 'approve']);
        Route::post('/salons/{id}/reject', [\App\Http\Controllers\Admin\SalonApprovalController::class, 'reject']);
        Route::post('/salons/{id}/request-corrections', [\App\Http\Controllers\Admin\SalonApprovalController::class, 'requestCorrections']);

        // Salon Directory API (Unprotected for now)
        Route::get('/salons', [\App\Http\Controllers\Api\SuperAdmin\SalonController::class, 'index']);
        Route::get('/salons/{id}', [\App\Http\Controllers\Api\SuperAdmin\SalonController::class, 'show']);
        // Where a salon's settlements are paid. ?reveal=1 shows the full
        // account number, and is audited.
        Route::get('/salons/{id}/bank-details', [\App\Http\Controllers\Api\SuperAdmin\SalonBankDetailsController::class, 'show']);
        Route::put('/salons/{id}/bank-details', [\App\Http\Controllers\Api\SuperAdmin\SalonBankDetailsController::class, 'update']);
        Route::get('/salons/{id}/payouts', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'forSalon']);
        Route::get('/salons/{salonId}/staff/{providerId}', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminStaffController::class, 'show']);
        // The directory is the only surface that holds partner-app salons, which
        // never passed through an enquiry to be assigned a collaborator.
        Route::post('/salons/{id}/assign-collaborator', [\App\Http\Controllers\Api\SuperAdmin\SalonController::class, 'assignCollaborator']);


        // Public Enquiries API (Unprotected for now to ease frontend testing)
        Route::get('/enquiries', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminEnquiryController::class, 'index']);
        Route::get('/salon-deletion-requests', [SalonDeletionRequestController::class, 'index']);
        Route::post('/salon-deletion-requests/{id}/review', [SalonDeletionRequestController::class, 'review'])->whereUuid('id');
        Route::get('/collaborators', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminEnquiryController::class, 'getCollaborators']);
        Route::post('/enquiries/{id}/assign', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminEnquiryController::class, 'assignCollaborator']);

        // Collaborator Management
        Route::get('/collaborators/stats', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminCollaboratorController::class, 'index']);
        Route::post('/collaborators', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminCollaboratorController::class, 'store']);
        Route::delete('/collaborators/{id}', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminCollaboratorController::class, 'destroy'])->whereUuid('id');
    });

    // Protected superadmin routes: signed in AND a SuperAdmin. A partner or
    // customer token is a valid token, so auth alone is not enough here.
        Route::middleware(['auth:sanctum', 'superadmin'])->group(function () {
        Route::post('/auth/logout', [SuperAdminAuthController::class, 'logout']);

        // First-Time Customer Offers
        Route::get('/offers/options', [\App\Http\Controllers\Api\SuperAdmin\FirstTimeOfferController::class, 'options']);
        Route::get('/offers', [\App\Http\Controllers\Api\SuperAdmin\FirstTimeOfferController::class, 'index']);
        Route::post('/offers', [\App\Http\Controllers\Api\SuperAdmin\FirstTimeOfferController::class, 'store']);
        Route::get('/offers/{id}', [\App\Http\Controllers\Api\SuperAdmin\FirstTimeOfferController::class, 'show']);
        Route::put('/offers/{id}', [\App\Http\Controllers\Api\SuperAdmin\FirstTimeOfferController::class, 'update']);
        Route::post('/offers/{id}/toggle-active', [\App\Http\Controllers\Api\SuperAdmin\FirstTimeOfferController::class, 'toggleActive']);
        Route::delete('/offers/{id}', [\App\Http\Controllers\Api\SuperAdmin\FirstTimeOfferController::class, 'destroy']);

        Route::apiResource('banners', \App\Http\Controllers\Api\SuperAdmin\BannerController::class);
        Route::post('/banners/preview', [\App\Http\Controllers\Api\SuperAdmin\BannerController::class, 'preview']);
        Route::post('/banners/{id}/track', [\App\Http\Controllers\Api\SuperAdmin\BannerController::class, 'track']);

        Route::get('/notice-center', [\App\Http\Controllers\Api\SuperAdmin\NoticeCenterController::class, 'index']);
        Route::post('/notice-center', [\App\Http\Controllers\Api\SuperAdmin\NoticeCenterController::class, 'store']);
        Route::get('/notification-templates', [\App\Http\Controllers\Api\SuperAdmin\NotificationTemplateController::class, 'index']);
        Route::put('/notification-templates/{key}', [\App\Http\Controllers\Api\SuperAdmin\NotificationTemplateController::class, 'update']);
        Route::post('/notification-templates/{key}/reset', [\App\Http\Controllers\Api\SuperAdmin\NotificationTemplateController::class, 'reset']);
        Route::post('/notification-templates/{key}/test', [\App\Http\Controllers\Api\SuperAdmin\NotificationTemplateController::class, 'test']);
        Route::post('/notification-templates/upload-image', [\App\Http\Controllers\Api\SuperAdmin\NotificationTemplateController::class, 'uploadImage']);

        // Subscriptions & Wallet Schemes
        Route::get('/subscriptions/plans', [\App\Http\Controllers\Api\SuperAdmin\SubscriptionPlanController::class, 'index']);
        Route::post('/subscriptions/plans', [\App\Http\Controllers\Api\SuperAdmin\SubscriptionPlanController::class, 'store']);
        Route::put('/subscriptions/plans/{id}', [\App\Http\Controllers\Api\SuperAdmin\SubscriptionPlanController::class, 'update']);
        Route::delete('/subscriptions/plans/{id}', [\App\Http\Controllers\Api\SuperAdmin\SubscriptionPlanController::class, 'destroy']);
        // The one plan whose benefits every Commission Model salon enjoys.
        Route::post('/subscriptions/commission-plan', [\App\Http\Controllers\Api\SuperAdmin\SubscriptionPlanController::class, 'setCommissionPlan']);
        Route::post('/salons/{id}/subscription', [\App\Http\Controllers\Api\SuperAdmin\SubscriptionPlanController::class, 'assignToSalon']);
        // Refused while the salon still has an open payout, so the boundary
        // between the old rate and the new one stays honest.
        Route::put('/salons/{id}/commission-rate', [\App\Http\Controllers\Api\SuperAdmin\SubscriptionPlanController::class, 'setCommissionRate']);
        Route::get('/salons/{id}/commission-history', [\App\Http\Controllers\Api\SuperAdmin\SubscriptionPlanController::class, 'commissionHistory']);
        Route::get('/salons/{id}/subscription-history', [\App\Http\Controllers\Api\SuperAdmin\SubscriptionPlanController::class, 'subscriptionHistory']);
        Route::get('/subscription-requests', [\App\Http\Controllers\Api\SuperAdmin\SubscriptionPlanController::class, 'getSubscriptionRequests']);

        Route::get('/settings/policy', [\App\Http\Controllers\Api\SuperAdmin\SettingsController::class, 'getPolicySettings']);
        Route::put('/settings/policy', [\App\Http\Controllers\Api\SuperAdmin\SettingsController::class, 'updatePolicySettings']);
        // The QR salons scan to pay BookALook, for plans and for payout dues.
        Route::post('/settings/payment-qr', [\App\Http\Controllers\Api\SuperAdmin\SettingsController::class, 'uploadPaymentQr']);
        Route::delete('/settings/payment-qr', [\App\Http\Controllers\Api\SuperAdmin\SettingsController::class, 'removePaymentQr']);

        // How invoices look. Separate from policy because it is branding, not
        // a rule anybody is bound by.
        Route::get('/settings/invoice', [\App\Http\Controllers\Api\SuperAdmin\SettingsController::class, 'getInvoiceSettings']);
        Route::put('/settings/invoice', [\App\Http\Controllers\Api\SuperAdmin\SettingsController::class, 'updateInvoiceSettings']);
        
        // App Version Management & Force Update Policies
        Route::get('/app-versions', [\App\Http\Controllers\Api\SuperAdmin\AppVersionManagementController::class, 'index']);
        Route::post('/app-versions/releases', [\App\Http\Controllers\Api\SuperAdmin\AppVersionManagementController::class, 'storeRelease']);
        Route::put('/app-versions/releases/{id}', [\App\Http\Controllers\Api\SuperAdmin\AppVersionManagementController::class, 'updateRelease']);
        Route::put('/app-versions/policies/{app}', [\App\Http\Controllers\Api\SuperAdmin\AppVersionManagementController::class, 'updatePolicy']);

        Route::apiResource('wallet-schemes', \App\Http\Controllers\Api\SuperAdmin\WalletSchemeController::class);

        // Payout runs: weekly for Subscription Plan salons, monthly for the
        // Commission Model.
        // Commission Model salons that owe BookALook, and the controls on one.
        Route::get('/commission-dues', [\App\Http\Controllers\Api\SuperAdmin\CommissionDuesController::class, 'index']);
        Route::post('/commission-dues/{salonId}/extend', [\App\Http\Controllers\Api\SuperAdmin\CommissionDuesController::class, 'extend']);
        Route::post('/commission-dues/{salonId}/pause', [\App\Http\Controllers\Api\SuperAdmin\CommissionDuesController::class, 'pause']);
        Route::post('/commission-dues/{salonId}/stage', [\App\Http\Controllers\Api\SuperAdmin\CommissionDuesController::class, 'stage']);
        Route::post('/commission-dues/{salonId}/remind', [\App\Http\Controllers\Api\SuperAdmin\CommissionDuesController::class, 'remind']);
        Route::post('/commission-dues/{salonId}/record-payment', [\App\Http\Controllers\Api\SuperAdmin\CommissionDuesController::class, 'recordPayment']);

        // What salon owners have written in from the Partner App.
        Route::get('/salon-requests', [\App\Http\Controllers\Api\SuperAdmin\SalonRequestController::class, 'index']);
        Route::post('/salon-requests/{id}/reply', [\App\Http\Controllers\Api\SuperAdmin\SalonRequestController::class, 'reply']);
        Route::post('/salon-requests/{id}/status', [\App\Http\Controllers\Api\SuperAdmin\SalonRequestController::class, 'updateStatus']);

        Route::get('/payouts', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'index']);
        Route::get('/payouts/inbox', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'inbox']);
        Route::get('/payouts/overview', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'overview']);
        Route::get('/payouts/export', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'export']);
        Route::post('/payouts/generate', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'generate']);
        Route::get('/payouts/{id}', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'show']);
        Route::post('/payouts/{id}/approve', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'approve']);
        Route::post('/payouts/{id}/distribute', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'distribute']);
        // A salon that owes pays by QR and uploads the screenshot; SuperAdmin checks it here.
        Route::post('/payouts/{id}/payments/{submissionId}/approve', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'approvePayment']);
        Route::post('/payouts/{id}/payments/{submissionId}/reject', [\App\Http\Controllers\Api\SuperAdmin\PayoutController::class, 'rejectPayment']);


        // Localities. One list, kept clean here, because two spellings of the
        // same neighbourhood would split it in half everywhere it is used.
        // The marketing catalogue. Central because Meta approves templates
        // against the one business account the whole platform sends from.
        Route::get('/campaign-templates', [\App\Http\Controllers\Api\SuperAdmin\CampaignTemplateController::class, 'index']);
        Route::post('/campaign-templates', [\App\Http\Controllers\Api\SuperAdmin\CampaignTemplateController::class, 'store']);
        Route::put('/campaign-templates/{id}', [\App\Http\Controllers\Api\SuperAdmin\CampaignTemplateController::class, 'update']);
        Route::delete('/campaign-templates/{id}', [\App\Http\Controllers\Api\SuperAdmin\CampaignTemplateController::class, 'destroy']);
        Route::get('/marketing/overview', [\App\Http\Controllers\Api\SuperAdmin\CampaignTemplateController::class, 'overview']);
        
        Route::get('/whatsapp-automations', [\App\Http\Controllers\Api\SuperAdmin\WhatsappAutomationController::class, 'index']);
        Route::put('/whatsapp-automations/{key}', [\App\Http\Controllers\Api\SuperAdmin\WhatsappAutomationController::class, 'update']);
        Route::post('/whatsapp-automations/{key}/test', [\App\Http\Controllers\Api\SuperAdmin\WhatsappAutomationController::class, 'test']);

        Route::get('/sub-areas', [\App\Http\Controllers\Api\SuperAdmin\SubAreaController::class, 'index']);
        Route::post('/sub-areas', [\App\Http\Controllers\Api\SuperAdmin\SubAreaController::class, 'store']);
        // Bulk. Send it once to be told what it would do, again with commit to
        // have it done.
        Route::post('/sub-areas/import', [\App\Http\Controllers\Api\SuperAdmin\SubAreaController::class, 'import']);
        Route::put('/sub-areas/{id}', [\App\Http\Controllers\Api\SuperAdmin\SubAreaController::class, 'update']);
        Route::delete('/sub-areas/{id}', [\App\Http\Controllers\Api\SuperAdmin\SubAreaController::class, 'destroy']);

        // Catalog Management. The master catalog is every salon's, so only the
        // platform owner may touch it. A salon owner removes a service from
        // their own salon through /partner/salons/{salon_id}/services instead.
        Route::middleware('superadmin')->group(function () {
            Route::get('/catalog', [\App\Http\Controllers\Api\SuperAdmin\CatalogController::class, 'index']);
            Route::post('/catalog/categories/upload-icon', [\App\Http\Controllers\Api\SuperAdmin\CatalogController::class, 'uploadIcon']);
            Route::post('/catalog/categories', [\App\Http\Controllers\Api\SuperAdmin\CatalogController::class, 'storeCategory']);
            Route::post('/catalog/templates', [\App\Http\Controllers\Api\SuperAdmin\CatalogController::class, 'storeTemplate']);
            Route::put('/catalog/categories/{id}/promote', [\App\Http\Controllers\Api\SuperAdmin\CatalogController::class, 'promoteCategory']);
            Route::put('/catalog/templates/{id}/promote', [\App\Http\Controllers\Api\SuperAdmin\CatalogController::class, 'promoteTemplate']);
            Route::put('/catalog/categories/{id}', [\App\Http\Controllers\Api\SuperAdmin\CatalogController::class, 'updateCategory']);
            Route::delete('/catalog/categories/{id}', [\App\Http\Controllers\Api\SuperAdmin\CatalogController::class, 'deleteCategory']);
            Route::put('/catalog/templates/{id}', [\App\Http\Controllers\Api\SuperAdmin\CatalogController::class, 'updateTemplate']);
            Route::delete('/catalog/templates/{id}', [\App\Http\Controllers\Api\SuperAdmin\CatalogController::class, 'deleteTemplate']);
        });
        
        // Appointments
        Route::get('/appointments', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminAppointmentController::class, 'index']);
        Route::post('/appointments/verify-qr', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminAppointmentController::class, 'verifyQrAndStartSession']);
        Route::post('/appointments/{id}/add-service', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminAppointmentController::class, 'addServiceMidAppointment']);
        // Money on a booking: what was paid, recording a payment, refunds.
        Route::get('/appointments/{id}/payments', [\App\Http\Controllers\Api\SuperAdmin\AppointmentPaymentController::class, 'show']);
        Route::post('/appointments/{id}/payments', [\App\Http\Controllers\Api\SuperAdmin\AppointmentPaymentController::class, 'store']);
        Route::post('/appointments/{id}/refunds/{refundId}/returned', [\App\Http\Controllers\Api\SuperAdmin\AppointmentPaymentController::class, 'refundReturned']);

        // Customer intelligence. Read-only: the owner sees the whole base, its
        // value and its booking behaviour without touching the records.
        Route::get('/customers', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminCustomerController::class, 'index']);
        Route::get('/customers/{id}', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminCustomerController::class, 'show']);
        Route::post('/customers/{id}/reset-booking-standing', [\App\Http\Controllers\Api\SuperAdmin\SuperAdminCustomerController::class, 'resetBookingStanding']);

        // Complaints, and the two things that can be done about one.
        Route::get('/complaints', [\App\Http\Controllers\Api\SuperAdmin\ComplaintController::class, 'index']);
        Route::get('/refund-tickets', [RefundTicketController::class, 'index'])->name('refund.admin.index');
        Route::get('/refund-tickets/{id}', [RefundTicketController::class, 'show'])->whereUuid('id')->name('refund.admin.show');
        Route::post('/refund-tickets/{id}/reply', [RefundTicketController::class, 'reply'])->whereUuid('id')->middleware('throttle:30,1')->name('refund.admin.reply');
        Route::get('/complaints/{id}', [\App\Http\Controllers\Api\SuperAdmin\ComplaintController::class, 'show']);
        Route::post('/complaints/{id}/warn', [\App\Http\Controllers\Api\SuperAdmin\ComplaintController::class, 'warn']);
        Route::post('/complaints/{id}/suspend', [\App\Http\Controllers\Api\SuperAdmin\ComplaintController::class, 'suspend']);
        Route::post('/complaints/{id}/dismiss', [\App\Http\Controllers\Api\SuperAdmin\ComplaintController::class, 'dismiss']);
        // Undoing a suspension is not resolving a complaint, so it hangs off
        // the salon rather than the complaint that caused it.
        Route::post('/salons/{salonId}/reinstate', [\App\Http\Controllers\Api\SuperAdmin\ComplaintController::class, 'reinstate']);

        // The audit trail. Read-only by design — entries are only ever written
        // as a side effect of the action they describe, and a log with an API
        // that can change it proves nothing.
        Route::get('/audit-log', [\App\Http\Controllers\Api\SuperAdmin\AuditLogController::class, 'index']);

        // Ratings across the platform, worst first.
        Route::get('/reviews', [\App\Http\Controllers\Api\SuperAdmin\PlatformReviewController::class, 'index']);
        Route::get('/salons/{salonId}/reviews', [\App\Http\Controllers\Api\SuperAdmin\PlatformReviewController::class, 'forSalon']);

        // Platform Reporting
        Route::get('/reports/overview', [\App\Http\Controllers\Api\SuperAdmin\PlatformReportController::class, 'overview']);
        Route::get('/reports/dashboard', [\App\Http\Controllers\Api\SuperAdmin\PlatformReportController::class, 'dashboard']);
        // What BookALook itself earns: plan payments and settled commission.
        Route::get('/reports/platform-revenue', [\App\Http\Controllers\Api\SuperAdmin\PlatformRevenueController::class, 'show']);
        Route::get('/reports/platform-revenue/monthly', [\App\Http\Controllers\Api\SuperAdmin\PlatformRevenueController::class, 'monthly']);
        Route::get('/reports/salons', [\App\Http\Controllers\Api\SuperAdmin\PlatformReportController::class, 'salons']);
        Route::get('/reports/cities', [\App\Http\Controllers\Api\SuperAdmin\PlatformReportController::class, 'cities']);
        Route::get('/reports/sub-areas', [\App\Http\Controllers\Api\SuperAdmin\PlatformReportController::class, 'subAreas']);
        Route::get('/reports/services', [\App\Http\Controllers\Api\SuperAdmin\PlatformReportController::class, 'services']);
        Route::get('/reports/crowd-analysis', [\App\Http\Controllers\Api\SuperAdmin\PlatformReportController::class, 'crowdAnalysis']);
        // What BookALook holds right now and how much of it is its own.
        Route::get('/reports/cash-position', [\App\Http\Controllers\Api\SuperAdmin\PlatformRevenueController::class, 'cashPosition']);
        // The analytics dashboard, one section per call so each tab loads alone.
        Route::get('/reports/analytics/{section}', [\App\Http\Controllers\Api\SuperAdmin\PlatformAnalyticsController::class, 'show'])
            ->whereIn('section', \App\Http\Controllers\Api\SuperAdmin\PlatformAnalyticsController::SECTIONS);
    });
});

Route::prefix('partner')->group(function () {
    Route::post('/auth/send-otp', [\App\Http\Controllers\Api\Partner\PartnerAuthController::class, 'sendOtp'])->middleware('throttle:otp-send');
    Route::post('/auth/verify-otp', [\App\Http\Controllers\Api\Partner\PartnerAuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
    
    Route::post('/register', [\App\Http\Controllers\Api\Partner\SalonRegistrationController::class, 'register']);

    Route::middleware('auth:sanctum')->group(function () {
        // The app asks this at launch: a 401 means the login has expired and
        // the partner is sent back to the phone screen.
        Route::get('/auth/check', [\App\Http\Controllers\Api\Partner\PartnerAuthController::class, 'check']);

        // Change the signed-in owner's, staff member's or collaborator's own
        // phone number, verified with an OTP to the new number. Outside the
        // plan check: it is the person's login, not a salon feature.
        Route::post('/me/phone/send-otp', [\App\Http\Controllers\Api\AccountPhoneController::class, 'sendCode'])->middleware('throttle:5,1');
        Route::post('/me/phone/verify', [\App\Http\Controllers\Api\AccountPhoneController::class, 'confirm'])->middleware('throttle:10,1');

        // Retrieve all salons owned by the authenticated admin
        Route::get('/salons', [\App\Http\Controllers\Api\Partner\SalonRegistrationController::class, 'mySalons']);

        // Always reachable, even when the plan has lapsed — otherwise a salon
        // that cannot reach the renew button could never get out of the lock.
        Route::get('/salons/{salon_id}/access', [\App\Http\Controllers\Api\Partner\SalonAccessController::class, 'show']);
        Route::get('/notifications', [\App\Http\Controllers\Api\Partner\PartnerNotificationController::class, 'index']);
        Route::post('/notifications/read-all', [\App\Http\Controllers\Api\Partner\PartnerNotificationController::class, 'markAllRead']);
        Route::post('/notifications/{id}/read', [\App\Http\Controllers\Api\Partner\PartnerNotificationController::class, 'markRead']);
        Route::post('/notifications/delete', [\App\Http\Controllers\Api\Partner\PartnerNotificationController::class, 'destroyMany']);
        Route::delete('/notifications/{id}', [\App\Http\Controllers\Api\Partner\PartnerNotificationController::class, 'destroy']);

        // Push notification devices, and the preferences behind them. The Partner
        // App gets its own set of paths rather than sharing the customer's, so
        // the two apps can evolve separately and so a partner's device list is
        // never served from a customer endpoint.
        Route::get('/devices', [\App\Http\Controllers\Api\Partner\DeviceController::class, 'index']);
        Route::post('/devices/register', [\App\Http\Controllers\Api\Partner\DeviceController::class, 'register']);
        Route::post('/devices/unregister', [\App\Http\Controllers\Api\Partner\DeviceController::class, 'unregister']);
        Route::post('/devices/activity', [\App\Http\Controllers\Api\Partner\DeviceController::class, 'activity']);
        Route::post('/notifications/{id}/engage', [\App\Http\Controllers\Api\SuperAdmin\NoticeCenterController::class, 'engage']);
        Route::get('/notifications/preferences', [\App\Http\Controllers\Api\Partner\NotificationPreferenceController::class, 'show']);
        Route::put('/notifications/preferences', [\App\Http\Controllers\Api\Partner\NotificationPreferenceController::class, 'update']);

        // Renewal and the wallet that pays for it.
        Route::get('/subscription/plans', [\App\Http\Controllers\Api\Partner\PartnerSubscriptionController::class, 'getPlans']);
        Route::get('/salons/{salon_id}/subscription', [\App\Http\Controllers\Api\Partner\PartnerSubscriptionController::class, 'getSubscription']);
        Route::post('/salons/{salon_id}/subscription/upgrade', [\App\Http\Controllers\Api\Partner\PartnerSubscriptionController::class, 'upgradeSubscription']);
        Route::post('/salons/{salon_id}/subscription/renew', [\App\Http\Controllers\Api\Partner\PartnerSubscriptionController::class, 'renew']);
        Route::post('/salons/{salon_id}/subscription/payment-request', [\App\Http\Controllers\Api\Partner\PartnerSubscriptionController::class, 'paymentRequest']);
        // What the salon is paid, or owes, and paying what it owes. Outside the
        // plan gate on purpose: an unsettled Commission Model month is what locks
        // a salon out, so seeing and paying the bill must always work.
        Route::get('/salons/{salon_id}/payouts', [\App\Http\Controllers\Api\Partner\PayrollController::class, 'salonPayouts']);
        // Where the salon stands with BookALook, and writing to it. Outside the
        // gate for the same reason: the lock screen is where this is needed.
        Route::get('/salons/{salon_id}/settlement-summary', [\App\Http\Controllers\Api\Partner\SalonSupportController::class, 'settlementSummary']);
        Route::get('/salons/{salon_id}/support-requests', [\App\Http\Controllers\Api\Partner\SalonSupportController::class, 'index']);
        Route::post('/salons/{salon_id}/support-requests', [\App\Http\Controllers\Api\Partner\SalonSupportController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/salons/{salon_id}/refund-tickets', [RefundTicketController::class, 'index'])->whereUuid('salon_id')->name('refund.partner.index');
        Route::get('/salons/{salon_id}/refund-tickets/{id}', [RefundTicketController::class, 'show'])->whereUuid(['salon_id', 'id'])->name('refund.partner.show');
        Route::post('/salons/{salon_id}/refund-tickets/{id}/reply', [RefundTicketController::class, 'reply'])->whereUuid(['salon_id', 'id'])->middleware('throttle:30,1')->name('refund.partner.reply');
        // The owner's bank details for settlements. Outside the plan gate too:
        // a salon must be able to say where to be paid whatever its plan.
        Route::get('/salons/{salon_id}/bank-details', [\App\Http\Controllers\Api\Partner\BankDetailsController::class, 'show']);
        Route::put('/salons/{salon_id}/bank-details', [\App\Http\Controllers\Api\Partner\BankDetailsController::class, 'update'])->middleware('throttle:20,1');
        Route::post('/salons/{salon_id}/bank-details/copy', [\App\Http\Controllers\Api\Partner\BankDetailsController::class, 'copy'])->middleware('throttle:20,1');
        Route::get('/bank-details/saved', [\App\Http\Controllers\Api\Partner\BankDetailsController::class, 'saved']);
        Route::get('/payment-details', [\App\Http\Controllers\Api\Partner\PayoutDuesController::class, 'paymentDetails']);
        Route::post('/salons/{salon_id}/payouts/{payout_id}/payment', [\App\Http\Controllers\Api\Partner\PayoutDuesController::class, 'submit'])->middleware('throttle:10,1');
        // Postpaid: no money changes hands here, so there is nothing to upload.
        Route::post('/salons/{salon_id}/subscription/commission-request', [\App\Http\Controllers\Api\Partner\PartnerSubscriptionController::class, 'commissionRequest']);
        // WhatsApp marketing is BookALook's own channel now; salons cannot start
        // campaigns. They can still look at, or cancel, ones started before.
        Route::get('/salons/{salon_id}/campaigns', [\App\Http\Controllers\Api\Partner\CampaignController::class, 'index']);
        Route::get('/salons/{salon_id}/campaigns/{id}', [\App\Http\Controllers\Api\Partner\CampaignController::class, 'show']);
        Route::post('/salons/{salon_id}/campaigns/{id}/cancel', [\App\Http\Controllers\Api\Partner\CampaignController::class, 'cancel']);

        // What the salon's own bookings say about it. How much of the answer
        // comes back depends on the plan.
        Route::get('/salons/{salon_id}/insights', [\App\Http\Controllers\Api\Partner\InsightsController::class, 'show']);
        Route::get('/salons/{salon_id}/walk-in/history', [\App\Http\Controllers\Api\Partner\WalkInController::class, 'history']);

        Route::get('/salons/{salon_id}/wallet', [\App\Http\Controllers\Api\Partner\PartnerWalletController::class, 'getWallet']);
        Route::post('/salons/{salon_id}/wallet/quote', [\App\Http\Controllers\Api\Partner\PartnerWalletController::class, 'quote']);
        Route::post('/salons/{salon_id}/wallet/redeem-commission', [\App\Http\Controllers\Api\Partner\PartnerWalletController::class, 'redeemCommission']);

        // A salon's own ratings. Outside the salon.active gate deliberately: an
        // owner whose plan has lapsed should still be able to read what their
        // customers said, and it is a read-only page.
        Route::get('/salons/{salon_id}/reviews', [\App\Http\Controllers\Api\Partner\SalonReviewController::class, 'index']);

        // Collaborators work across salons, not inside one — so none of this
        // can sit behind the salon.active gate.
        Route::get('/collaborator/assigned-enquiries', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'getAssignedEnquiries']);
        Route::post('/collaborator/salon-deletion-requests', [SalonDeletionRequestController::class, 'store'])->middleware('throttle:20,1');
        Route::get('/collaborator/salon-deletion-requests/{id}', [SalonDeletionRequestController::class, 'show'])->whereUuid('id');
        Route::get('/collaborator/onboarded-salons', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'onboardedSalons']);
        Route::get('/collaborator/approved-salons', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'approvedSalons']);
        // Existing salons SuperAdmin assigned from the directory. Not onboarding
        // work — these already exist and just needed somebody looking after them.
        Route::get('/collaborator/assigned-salons', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'assignedSalons']);
        Route::get('/collaborator/me', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'profile']);
        Route::put('/collaborator/me', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'updateProfile']);
        // Plans running out on salons this collaborator onboarded. They cannot
        // renew one — they can ring the owner, which is the point.
        Route::get('/collaborator/alerts', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'alerts']);
        // The bell on Home. Its own paths rather than the owner's /notifications,
        // because a collaborator's inbox is scoped to the salons assigned to
        // them and an owner answering for a single salon is a different screen.
        Route::get('/collaborator/notifications', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'notifications']);
        Route::post('/collaborator/notifications/read-all', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'markAllNotificationsRead']);
        Route::post('/collaborator/notifications/{id}/read', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'markNotificationRead']);
        Route::post('/collaborator/notifications/delete', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'deleteNotifications']);
        Route::delete('/collaborator/notifications/{id}', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'deleteNotification']);
        Route::get('/collaborator/master-catalog', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'masterCatalog']);
        // What a rejected salon already holds, so a correction is an edit and
        // not a retype.
        Route::get('/collaborator/salons/{salonId}/submission', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'submittedSalon']);
        // Direct salon onboarding by collaborator (without enquiry)
        Route::post('/collaborator/onboard', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'onboardDirect']);
        // The assignment is the enquiry way to onboard a salon, where the enquiry id
        // is part of the address rather than something the body claims.
        Route::post('/collaborator/enquiries/{enquiryId}/onboard', [\App\Http\Controllers\Api\Partner\CollaboratorController::class, 'onboard']);
    });

    // Everything a salon actually operates with. Closed while the plan is lapsed.
    Route::middleware(['auth:sanctum', 'salon.active'])->group(function () {
        // Service Management
        Route::get('/salons/{salon_id}/master-catalog', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'getMasterCatalog']);
        Route::get('/salons/{salon_id}/services', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'getSalonServices']);
        Route::get('/salons/{salon_id}/unassigned-services', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'getUnassignedServices']);
        Route::post('/salons/{salon_id}/services', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'addService']);
        Route::put('/salons/{salon_id}/services/{service_id}', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'updateService']);
        Route::delete('/salons/{salon_id}/services/{service_id}', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'deleteService']);
        
        // Combos
        Route::get('/salons/{salon_id}/combos', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'getCombos']);
        Route::post('/salons/{salon_id}/combos', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'createCombo']);
        Route::put('/salons/{salon_id}/combos/{combo_id}', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'updateCombo']);
        Route::delete('/salons/{salon_id}/combos/{combo_id}', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'deleteCombo']);
        
        // Staff Assignment
        Route::get('/salons/{salon_id}/services/{service_id}/staff', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'getServiceStaff']);
        Route::post('/salons/{salon_id}/services/{service_id}/staff', [\App\Http\Controllers\Api\Partner\ServiceManagementController::class, 'assignServiceStaff']);

        // Salon Settings (Working Hours, etc.)
        Route::put('/salons/{salon_id}', [\App\Http\Controllers\Api\Partner\SalonSettingsController::class, 'updateProfile']);
        Route::post('/salons/{salon_id}/deactivate', [\App\Http\Controllers\Api\Partner\SalonSettingsController::class, 'deactivate']);
        Route::get('/salons/{salon_id}/working-hours', [\App\Http\Controllers\Api\Partner\SalonSettingsController::class, 'getWorkingHours']);
        Route::put('/salons/{salon_id}/working-hours', [\App\Http\Controllers\Api\Partner\SalonSettingsController::class, 'updateWorkingHours']);
        // Where the salon is. Customers see the nearest first, so an unpinned
        // salon sorts last however good it is.
        Route::get('/salons/{salon_id}/location', [\App\Http\Controllers\Api\Partner\SalonSettingsController::class, 'getLocation']);
        Route::put('/salons/{salon_id}/location', [\App\Http\Controllers\Api\Partner\SalonSettingsController::class, 'updateLocation']);
        // The link the owner's printable QR poster carries.
        Route::get('/salons/{salon_id}/qr-code', [\App\Http\Controllers\Api\Partner\SalonSettingsController::class, 'qrCode']);

        // Emergency day closure + mass reschedule
        Route::get('/salons/{salon_id}/closures', [\App\Http\Controllers\Api\Partner\SalonClosureController::class, 'index']);
        Route::get('/salons/{salon_id}/closures/preview', [\App\Http\Controllers\Api\Partner\SalonClosureController::class, 'preview']);
        Route::post('/salons/{salon_id}/closures', [\App\Http\Controllers\Api\Partner\SalonClosureController::class, 'store']);
        Route::delete('/salons/{salon_id}/closures/{closure_id}', [\App\Http\Controllers\Api\Partner\SalonClosureController::class, 'destroy']);

        // Staff Management
        Route::get('/salons/{salon_id}/admin-provider', [\App\Http\Controllers\Api\Partner\AdminProviderController::class, 'status']);
        Route::post('/salons/{salon_id}/admin-provider/toggle', [\App\Http\Controllers\Api\Partner\AdminProviderController::class, 'toggle']);
        Route::get('/salons/{salon_id}/staff', [\App\Http\Controllers\Api\Partner\StaffManagementController::class, 'index']);
        Route::post('/salons/{salon_id}/staff', [\App\Http\Controllers\Api\Partner\StaffManagementController::class, 'store']);
        Route::put('/salons/{salon_id}/staff/{staff_id}', [\App\Http\Controllers\Api\Partner\StaffManagementController::class, 'update']);
        Route::delete('/salons/{salon_id}/staff/{staff_id}', [\App\Http\Controllers\Api\Partner\StaffManagementController::class, 'destroy']);
        Route::get('/salons/{salon_id}/provider-profile', [\App\Http\Controllers\Api\Partner\StaffManagementController::class, 'myProfile']);
        Route::get('/salons/{salon_id}/provider/me', [\App\Http\Controllers\Api\Partner\StaffManagementController::class, 'myProfile']);
        
        // Staff Leaves
        Route::get('/salons/{salon_id}/leaves', [\App\Http\Controllers\Api\Partner\StaffManagementController::class, 'getLeaves']);
        Route::put('/salons/{salon_id}/leaves/{leave_id}/status', [\App\Http\Controllers\Api\Partner\StaffManagementController::class, 'updateLeaveStatus']);
        Route::post('/salons/{salon_id}/leaves', [\App\Http\Controllers\Api\Partner\StaffManagementController::class, 'requestLeave']);
        Route::get('/salons/{salon_id}/my-leaves', [\App\Http\Controllers\Api\Partner\StaffManagementController::class, 'myLeaves']);

        // Payroll
        Route::get('/me/payroll', [\App\Http\Controllers\Api\Partner\PayrollController::class, 'mine']);
        Route::get('/salons/{salon_id}/payroll', [\App\Http\Controllers\Api\Partner\PayrollController::class, 'index']);
        Route::post('/salons/{salon_id}/payroll/recalculate', [\App\Http\Controllers\Api\Partner\PayrollController::class, 'recalculate']);
        Route::get('/salons/{salon_id}/payroll/staff/{provider_id}', [\App\Http\Controllers\Api\Partner\PayrollController::class, 'show']);
        Route::post('/salons/{salon_id}/payroll/{payslip_id}/mark-paid', [\App\Http\Controllers\Api\Partner\PayrollController::class, 'markPaid']);
        Route::post('/salons/{salon_id}/payroll/{payslip_id}/mark-unpaid', [\App\Http\Controllers\Api\Partner\PayrollController::class, 'markUnpaid']);

        // The salon's own copy of the weekly settlement


        // Appointments
        Route::get('/salons/{salon_id}/appointments', [\App\Http\Controllers\Api\Partner\AppointmentController::class, 'index']);
        // One booking, opened from a tapped push notification.
        Route::get('/salons/{salon_id}/appointments/{id}', [\App\Http\Controllers\Api\Partner\AppointmentController::class, 'show'])->whereUuid('id');
        // Walk-ins. Staff serve themselves; an admin picks who is serving.
        Route::get('/salons/{salon_id}/walk-in/options', [\App\Http\Controllers\Api\Partner\WalkInController::class, 'options']);
        Route::post('/salons/{salon_id}/walk-in/preview', [\App\Http\Controllers\Api\Partner\WalkInController::class, 'preview']);
        Route::post('/salons/{salon_id}/appointments/walk-in', [\App\Http\Controllers\Api\Partner\WalkInController::class, 'store']);
        // Dynamic bill adjustment while an appointment is in progress
        Route::post('/salons/{salon_id}/appointments/{id}/add-service', [\App\Http\Controllers\Api\Partner\CheckInController::class, 'addService']);
        Route::delete('/salons/{salon_id}/appointments/{id}/additions/{addition_id}', [\App\Http\Controllers\Api\Partner\CheckInController::class, 'removeService']);

        // Check-in, billing and payment collection
        Route::get('/salons/{salon_id}/check-in/pending', [\App\Http\Controllers\Api\Partner\CheckInController::class, 'pending']);
        Route::post('/salons/{salon_id}/check-in/resolve', [\App\Http\Controllers\Api\Partner\CheckInController::class, 'resolve']);
        Route::post('/salons/{salon_id}/appointments/{id}/start', [\App\Http\Controllers\Api\Partner\CheckInController::class, 'start']);
        Route::get('/salons/{salon_id}/appointments/{id}/bill', [\App\Http\Controllers\Api\Partner\CheckInController::class, 'bill']);
        Route::post('/salons/{salon_id}/appointments/{id}/collect-payment', [\App\Http\Controllers\Api\Partner\CheckInController::class, 'collectPayment']);
        // Payments the customer made to the salon (advance, part payments),
        // and refunds of money the salon took.
        Route::get('/salons/{salon_id}/appointments/{id}/payments', [\App\Http\Controllers\Api\Partner\AppointmentPaymentController::class, 'show']);
        Route::post('/salons/{salon_id}/appointments/{id}/payments', [\App\Http\Controllers\Api\Partner\AppointmentPaymentController::class, 'store'])->middleware('throttle:30,1');
        Route::post('/salons/{salon_id}/appointments/{id}/refunds/{refundId}/returned', [\App\Http\Controllers\Api\Partner\AppointmentPaymentController::class, 'refundReturned']);
        Route::post('/appointments/{id}/no-show', [\App\Http\Controllers\Api\Partner\AppointmentController::class, 'markNoShow']);
        Route::post('/appointments/{id}/complete', [\App\Http\Controllers\Api\Partner\AppointmentController::class, 'complete']);

        // Salon Offers & Discounts Management
        Route::get('/salons/{salon_id}/offers/options', [\App\Http\Controllers\Api\Partner\SalonOfferController::class, 'options']);
        Route::get('/salons/{salon_id}/offers', [\App\Http\Controllers\Api\Partner\SalonOfferController::class, 'index']);
        Route::post('/salons/{salon_id}/offers', [\App\Http\Controllers\Api\Partner\SalonOfferController::class, 'store']);
        Route::get('/salons/{salon_id}/offers/{id}', [\App\Http\Controllers\Api\Partner\SalonOfferController::class, 'show']);
        Route::put('/salons/{salon_id}/offers/{id}', [\App\Http\Controllers\Api\Partner\SalonOfferController::class, 'update']);
        Route::post('/salons/{salon_id}/offers/{id}/toggle-active', [\App\Http\Controllers\Api\Partner\SalonOfferController::class, 'toggleActive']);
        Route::delete('/salons/{salon_id}/offers/{id}', [\App\Http\Controllers\Api\Partner\SalonOfferController::class, 'destroy']);
    });
});
