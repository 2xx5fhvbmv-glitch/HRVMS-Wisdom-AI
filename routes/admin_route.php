<?php

/** Routes without login ***/
Route::prefix(config('settings.route_prefix.admin'))->namespace('Admin')->group(function () {
  Route::get('/', 'LoginController@showLoginForm')->name('admin.loginindex');
  Route::post('/do-login', 'LoginController@login')->middleware('throttle:admin-login')->name('admin.login');
  Route::get('/request-password', 'ForgotPasswordController@requestPassword')->name('admin.password.request');
  Route::post('/request-password-submit', 'ForgotPasswordController@requestPasswordSubmit')->middleware('throttle:admin-password-reset')->name('admin.password.request-submit');
  Route::get('/reset-password/{token}', 'ForgotPasswordController@resetPassword')->name('admin.password.reset');
  Route::post('/reset-password-submit', 'ForgotPasswordController@resetPasswordSubmit')->middleware('throttle:admin-password-reset')->name('admin.password.reset-submit');
  Route::get('/permission-denied', 'LoginController@permissionDenied')->name('admin.permission.denied');
  // MFA login step 2 (password already verified; session holds a short-lived pending marker).
  Route::get('/two-factor', 'TwoFactorController@challenge')->name('admin.2fa.challenge');
  Route::post('/two-factor', 'TwoFactorController@verify')->middleware('throttle:admin-login')->name('admin.2fa.verify');
  Route::post('/two-factor/passkey/options', 'PasskeyController@loginOptions')->middleware('throttle:admin-login')->name('admin.passkey.login.options');
  Route::post('/two-factor/passkey', 'PasskeyController@login')->middleware('throttle:admin-login')->name('admin.passkey.login');
});

/*** Admin Authenticated Routes ***/
    Route::prefix(config('settings.route_prefix.admin'))->middleware(['auth:admin','forcePasswordChange:admin','admin.security','revalidate'])->namespace('Admin')->group(function () {

    /*** Logout ***/
    Route::get('/logout', 'LoginController@logout')->name('admin.logout');

    /*** MFA enrolment + step-up re-auth ***/
    Route::get('/two-factor/setup', 'TwoFactorController@setup')->name('admin.2fa.setup');
    Route::post('/two-factor/setup', 'TwoFactorController@confirm')->middleware('throttle:admin-login')->name('admin.2fa.confirm');
    Route::get('/confirm-identity', 'TwoFactorController@reauthForm')->name('admin.reauth');
    Route::post('/confirm-identity', 'TwoFactorController@reauth')->middleware('throttle:admin-login')->name('admin.reauth.submit');
    Route::post('/passkeys/options', 'PasskeyController@registerOptions')->middleware('admin.reauth')->name('admin.passkey.register.options');
    Route::post('/passkeys', 'PasskeyController@register')->middleware('admin.reauth')->name('admin.passkey.register');
    Route::post('/passkeys/{id}/delete', 'PasskeyController@destroy')->middleware('admin.reauth')->name('admin.passkey.destroy');


    /***** Start Admin to Resort Login ****/
    Route::post('/admin-to-resort', 'LoginController@AdminToResort')->middleware('admin.reauth')->name('AdminToResort');
    Route::get('/admin/end-impersonation','LoginController@endImpersonation')->name('endImpersonation');

    /**** End of Resort Direct Login ****/
    /*** Dashboard ***/
    Route::get('/dashboard', 'AdminDashboardController@dashboard')->name('admin.dashboard');

    Route::group(['middleware' => ['hasModuleAccess']], function () {
        /** Admin Module **/
        Route::get('/admins', 'AdminController@index')->name('admin.index');
        Route::get('/admins/create', 'AdminController@create')->name('admin.create');
        Route::post('/admins/store', 'AdminController@store')->middleware('admin.reauth')->name('admin.store');
        Route::get('/admins/list', 'AdminController@list')->name('admin.list');
        Route::get('/admins/edit/{id}', 'AdminController@edit')->name('admin.edit');
        Route::post('/admins/update/{id}', 'AdminController@update')->middleware('admin.reauth')->whereNumber('id')->name('admin.update');
        Route::delete('/admins/destroy/{id}', 'AdminController@destroy')->middleware('admin.reauth')->whereNumber('id')->name('admin.destroy');
        Route::post('/admins/inactive/{id}', 'AdminController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.inactive');
        Route::post('/admins/active/{id}', 'AdminController@active')->middleware('admin.reauth')->whereNumber('id')->name('admin.active');
        Route::get('/admins/massremove', 'AdminController@massremove')->middleware('admin.reauth')->name('admin.massremove');

        Route::post('/admins/check-email-exists', 'AdminController@checkEmailExists')->name('admin.checkEmailExists');
        Route::post('/admins/block/{id}', 'AdminController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.block');

        /*** Settings ***/
        Route::get('/settings/update', 'SettingsController@updateSettings')->name('settings.update');
        Route::post('/settings/save', 'SettingsController@saveSettings')->middleware('admin.reauth')->name('settings.save');

        /** Email template Module **/
        Route::get('/email-templates', 'EmailTemplateController@index')->name('admin.emailTemplate.index');
        Route::get('/email-templates/list', 'EmailTemplateController@emailTemplateList')->name('admin.emailTemplate.list');
        Route::get('/email-templates/edit/{id}', 'EmailTemplateController@emailTemplateEdit')->name('admin.emailTemplate.edit');
        Route::post('/email-templates/update/{id}', 'EmailTemplateController@emailTemplateUpdate')->name('admin.emailTemplate.update');
        Route::get('/email-templates/create', 'EmailTemplateController@create')->name('admin.emailTemplate.create');
        Route::post('/email-templates/store', 'EmailTemplateController@store')->name('admin.emailTemplate.store');

        /** Admin profile **/
        Route::get('/profile/edit', 'AdminController@profile')->name('admin.profile');
        Route::post('/profile/update', 'AdminController@profileUpdate')->name('admin.updateProfile');
        Route::post('/change-password', 'AdminController@changePassword')->name('admin.changePassword');   // no admin.reauth: a new admin must change it before MFA exists; old password + lockout guard it

        /**Role Module **/
        Route::get('/roles', 'RolePermissionController@index')->name('admin.role.index');
        Route::get('/roles/list', 'RolePermissionController@list')->name('admin.role.list');
        Route::get('/roles/create', 'RolePermissionController@create')->name('admin.role.create');
        Route::post('/roles/store', 'RolePermissionController@store')->middleware('admin.reauth')->name('admin.role.store');
        Route::get('/roles/edit/{id}', 'RolePermissionController@edit')->name('admin.role.edit');
        Route::delete('/roles/destroy/{id}', 'RolePermissionController@destroy')->middleware('admin.reauth')->name('admin.role.destroy');
        Route::post('/roles/update/{id}', 'RolePermissionController@update')->middleware('admin.reauth')->name('admin.role.update');
        Route::get('/roles/edit-permissions/{id}', 'RolePermissionController@editRolePermissions')->name('admin.role.edit_role_permissions');
        Route::post('/roles/update-permissions/{id}', 'RolePermissionController@updateRolePermissions')->middleware('admin.reauth')->name('admin.role.update_role_permissions');
        Route::get('/roles/massremove', 'RolePermissionController@massremove')->middleware('admin.reauth')->name('admin.role.massremove');
        Route::post('/roles/block/{id}', 'RolePermissionController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.role.block');
        Route::post('/roles/active/{id}', 'RolePermissionController@active')->middleware('admin.reauth')->whereNumber('id')->name('admin.role.active');


        /**Resorts Module**/
        Route::get('/resorts', 'ResortsController@index')->name('admin.resorts.index');
        Route::get('resorts/archived', 'ResortsController@archived')->name('admin.resorts.archived');
        Route::get('/resorts/create', 'ResortsController@create')->name('admin.resorts.create');
        Route::post('/resorts/store', 'ResortsController@store')->name('admin.resorts.store');
        Route::get('/resorts/list', 'ResortsController@list')->name('admin.resorts.list');
        Route::get('/resorts/archived-list', 'ResortsController@archivedlist')->name('admin.resorts.archivedList');
        Route::get('/resorts/edit/{id}', 'ResortsController@edit')->name('admin.resorts.edit');
        Route::post('/resorts/update/{id}', 'ResortsController@update')->middleware('admin.reauth')->whereNumber('id')->name('admin.resorts.update');
        Route::delete('/resorts/destroy/{id}', 'ResortsController@destroy')->middleware('admin.reauth')->name('admin.resorts.destroy');
        Route::post('/resorts/restore/{id}', 'ResortsController@restore')->middleware('admin.reauth')->name('admin.resorts.restore');
        Route::post('/resorts/inactive/{id}', 'ResortsController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.resorts.inactive');   // own name: a duplicate name broke route:cache
        Route::post('/resorts/active/{id}', 'ResortsController@active')->middleware('admin.reauth')->whereNumber('id')->name('admin.resorts.active');
        Route::get('/resorts/mass-remove', 'ResortsController@massremove')->middleware('admin.reauth')->name('admin.resorts.massremove');
        Route::post('/resorts/block/{id}', 'ResortsController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.resorts.block');

        /** Resort Data Setup — migrate a client's exports from their previous HR system **/
        Route::get('/resort-data-setup', 'ResortDataSetupController@index')->name('admin.resort_data_setup.index');
        Route::get('/resort-data-setup/{resort}', 'ResortDataSetupController@show')->name('admin.resort_data_setup.show');
        Route::post('/resort-data-setup/{resort}/upload', 'ResortDataSetupController@upload')->name('admin.resort_data_setup.upload');
        Route::post('/resort-data-setup/{resort}/files/{fileId}/mapping', 'ResortDataSetupController@mapping')->name('admin.resort_data_setup.mapping');
        Route::post('/resort-data-setup/{resort}/files/{fileId}/remove', 'ResortDataSetupController@remove')->name('admin.resort_data_setup.remove');
        Route::post('/resort-data-setup/{resort}/options', 'ResortDataSetupController@options')->name('admin.resort_data_setup.options');
        Route::post('/resort-data-setup/{resort}/validate', 'ResortDataSetupController@validateImport')->name('admin.resort_data_setup.validate');
        Route::post('/resort-data-setup/{resort}/import', 'ResortDataSetupController@import')->middleware('admin.reauth')->name('admin.resort_data_setup.import');
        Route::post('/resort-data-setup/{resort}/credentials/clear', 'ResortDataSetupController@clearCredentials')->name('admin.resort_data_setup.clear_credentials');
        Route::post('/resort-data-setup/{resort}/imports/{import}/undo', 'ResortDataSetupController@undo')->middleware('admin.reauth')->name('admin.resort_data_setup.undo');

        /** AI Usage — calls / cache hits / tokens / cost per resort per month (read-only) **/
        Route::get('/ai-usage', 'AiUsageController@index')->name('admin.ai_usage.index');

        /** Billing (module 6) — subscriptions, monthly invoices, manual "mark paid"; no payment collection **/
        Route::get('/billing', 'BillingController@index')->name('admin.billing.index');
        Route::post('/billing/subscriptions/update/{resortId}', 'BillingController@updateSubscription')->whereNumber('resortId')->name('admin.billing.subscription.update');
        Route::post('/billing/invoices/store', 'BillingController@store')->name('admin.billing.store');
        Route::get('/billing/invoices/{id}', 'BillingController@show')->whereNumber('id')->name('admin.billing.show');
        Route::get('/billing/invoices/{id}/pdf', 'BillingController@pdf')->whereNumber('id')->name('admin.billing.pdf');
        Route::post('/billing/invoices/update-paid/{id}', 'BillingController@updatePaid')->middleware('admin.reauth')->whereNumber('id')->name('admin.billing.update_paid');

        /** Industries (client CR 7) — the list the super admin keeps; an industry only suggests a starter pack **/
        Route::get('/industries', 'IndustryController@index')->name('admin.industries.index');
        Route::post('/industries/save/{id?}', 'IndustryController@save')->whereNumber('id')->name('admin.industries.save');
        /** Groups of companies (client CR Part 2) — a group owns several organizations, used for cost sharing **/
        Route::get('/company-groups', 'CompanyGroupController@index')->name('admin.company_groups.index');
        Route::post('/company-groups/save/{id?}', 'CompanyGroupController@save')->whereNumber('id')->name('admin.company_groups.save');
        Route::post('/company-groups/assign', 'CompanyGroupController@assign')->name('admin.company_groups.assign');

        /** Demo ENV (DEMO_MODE only — 404 otherwise) **/
        Route::get('/demo-env', 'DemoEnvController@index')->name('admin.demo_env.index');
        Route::post('/demo-env/reset', 'DemoEnvController@reset')->middleware('admin.reauth')->name('admin.demo_env.reset');
        Route::get('/resort/edit-permissions/{id}', 'ResortsController@editPermissions')->name('admin.resorts.edit_permissions');
        Route::post('/resort/update-permissions/{id}', 'ResortsController@updatePermissions')->middleware('admin.reauth')->name('admin.resorts.update_permissions');
        Route::post('/resort/update-approval-flow/{id}', 'ResortsController@updateApprovalFlow')->middleware('admin.reauth')->whereNumber('id')->name('admin.resorts.update_approval_flow');
        Route::post('/resort/starter-pack/preview/{id}', 'StarterPackController@preview')->whereNumber('id')->name('admin.resorts.starter_pack.preview');
        Route::post('/resort/starter-pack/apply/{id}', 'StarterPackController@apply')->middleware('admin.reauth')->whereNumber('id')->name('admin.resorts.starter_pack.apply');

        // AJAX Route
        Route::get('/get-positions-by-department', 'ResortsController@getPositionsByDepartment');

        /**Divisions Module **/
        Route::get('/divisions', 'DivisionController@index')->name('admin.divisions.index');
        Route::get('/divisions/list', 'DivisionController@list')->name('admin.divisions.list');
        Route::get('/divisions/create', 'DivisionController@create')->name('admin.divisions.create');
        Route::post('/divisions/store', 'DivisionController@store')->middleware('admin.reauth')->name('admin.divisions.store');
        Route::get('/divisions/edit/{id}', 'DivisionController@edit')->name('admin.divisions.edit');
        Route::delete('/divisions/destroy/{id}', 'DivisionController@destroy')->middleware('admin.reauth')->whereNumber('id')->name('admin.divisions.destroy');
        Route::post('/divisions/update/{id}', 'DivisionController@update')->middleware('admin.reauth')->whereNumber('id')->name('admin.divisions.update');
        Route::get('/divisions/massremove', 'DivisionController@massremove')->middleware('admin.reauth')->name('admin.divisions.massremove');
        Route::post('/divisions/inactive/{id}', 'DivisionController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.divisions.block');
        Route::post('/divisions/active/{id}', 'DivisionController@active')->middleware('admin.reauth')->whereNumber('id')->name('admin.divisions.active');
        Route::get('/divisions/sample-sheet', 'DivisionController@downloadSample')->name('admin.divisions.sample');
        Route::post('/divisions/import', 'DivisionController@import')->middleware('admin.reauth')->name('admin.divisions.import');

        /**Departments Module **/
        Route::get('/department', 'DepartmentController@index')->name('admin.department.index');
        Route::get('/department/list', 'DepartmentController@list')->name('admin.department.list');
        Route::get('/department/create', 'DepartmentController@create')->name('admin.department.create');
        Route::post('/department/store', 'DepartmentController@store')->middleware('admin.reauth')->name('admin.department.store');
        Route::get('/department/edit/{id}', 'DepartmentController@edit')->name('admin.department.edit');
        Route::delete('/department/destroy/{id}', 'DepartmentController@destroy')->middleware('admin.reauth')->whereNumber('id')->name('admin.department.destroy');
        Route::post('/department/update/{id}', 'DepartmentController@update')->middleware('admin.reauth')->whereNumber('id')->name('admin.department.update');
        Route::get('/department/massremove', 'DepartmentController@massremove')->middleware('admin.reauth')->name('admin.department.massremove');
        Route::post('/department/inactive/{id}', 'DepartmentController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.department.block');
        Route::post('/department/active/{id}', 'DepartmentController@active')->middleware('admin.reauth')->whereNumber('id')->name('admin.department.active');
        Route::get('/department/sample-sheet', 'DepartmentController@downloadSample')->name('admin.department.sample');
        Route::post('/department/import', 'DepartmentController@import')->middleware('admin.reauth')->name('admin.department.import');

        /**Sections Module **/
        Route::get('/sections', 'SectionController@index')->name('admin.sections.index');
        Route::get('/sections/list', 'SectionController@list')->name('admin.sections.list');
        Route::get('/sections/create', 'SectionController@create')->name('admin.sections.create');
        Route::post('/sections/store', 'SectionController@store')->middleware('admin.reauth')->name('admin.sections.store');
        Route::get('/sections/edit/{id}', 'SectionController@edit')->name('admin.sections.edit');
        Route::delete('/sections/destroy/{id}', 'SectionController@destroy')->middleware('admin.reauth')->whereNumber('id')->name('admin.sections.destroy');
        Route::post('/sections/update/{id}', 'SectionController@update')->middleware('admin.reauth')->whereNumber('id')->name('admin.sections.update');
        Route::get('/sections/massremove', 'SectionController@massremove')->middleware('admin.reauth')->name('admin.sections.massremove');
        Route::post('/sections/inactive/{id}', 'SectionController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.sections.block');
        Route::post('/sections/active/{id}', 'SectionController@active')->middleware('admin.reauth')->whereNumber('id')->name('admin.sections.active');
        Route::get('/sections/sample-sheet', 'SectionController@downloadSample')->name('admin.sections.sample');
        Route::post('/sections/import', 'SectionController@import')->middleware('admin.reauth')->name('admin.sections.import');

        /**Positions Module **/
        Route::get('/positions', 'PositionController@index')->name('admin.positions.index');
        Route::get('/positions/list', 'PositionController@list')->name('admin.positions.list');
        Route::get('/positions/create', 'PositionController@create')->name('admin.positions.create');
        Route::post('/positions/store', 'PositionController@store')->middleware('admin.reauth')->name('admin.positions.store');
        Route::get('/positions/edit/{id}', 'PositionController@edit')->name('admin.positions.edit');
        Route::delete('/positions/destroy/{id}', 'PositionController@destroy')->middleware('admin.reauth')->whereNumber('id')->name('admin.positions.destroy');
        Route::post('/positions/update/{id}', 'PositionController@update')->middleware('admin.reauth')->whereNumber('id')->name('admin.positions.update');
        Route::get('/positions/massremove', 'PositionController@massremove')->middleware('admin.reauth')->name('admin.positions.massremove');
        Route::get('/positions/edit-permissions/{id}', 'PositionController@editPermissions')->name('admin.positions.edit_permissions');
        Route::post('/positions/update-permissions/{id}', 'PositionController@updatePermissions')->middleware('admin.reauth')->whereNumber('id')->name('admin.positions.update_permissions');
        Route::post('/positions/inactive/{id}', 'PositionController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.positions.block');
        Route::post('/positions/active/{id}', 'PositionController@active')->middleware('admin.reauth')->whereNumber('id')->name('admin.positions.active');
        Route::get('/positions/sample-sheet', 'PositionController@downloadSample')->name('admin.positions.sample');
        Route::post('/positions/import', 'PositionController@import')->middleware('admin.reauth')->name('admin.positions.import');

        /** Notification Module */
        Route::get('/notifications', 'NotificationController@index')->name('admin.notifications.index');
        Route::get('/notifications/list', 'NotificationController@list')->name('admin.notifications.list');
        Route::get('/notifications/create', 'NotificationController@create')->name('admin.notifications.create');
        Route::post('/notifications/store', 'NotificationController@store')->middleware('admin.reauth')->name('admin.notifications.store');
        Route::get('/notifications/edit/{id}', 'NotificationController@edit')->name('admin.notifications.edit');
        Route::delete('/notifications/destroy/{id}', 'NotificationController@destroy')->middleware('admin.reauth')->whereNumber('id')->name('admin.notifications.destroy');
        Route::post('/notifications/update/{id}', 'NotificationController@update')->middleware('admin.reauth')->whereNumber('id')->name('admin.notifications.update');
        Route::get('/notifications/massremove', 'NotificationController@massremove')->middleware('admin.reauth')->name('admin.notifications.massremove');
        Route::post('/notifications/block/{id}', 'NotificationController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.notifications.block');
        Route::post('/notifications/active/{id}', 'NotificationController@active')->middleware('admin.reauth')->whereNumber('id')->name('admin.notifications.active');

        /**Public Holidays Module **/
        Route::get('/public_holidays', 'PublicHolidayController@index')->name('admin.public_holidays.index');
        Route::get('/public_holidays/list', 'PublicHolidayController@list')->name('admin.public_holidays.list');
        Route::get('/public_holidays/create', 'PublicHolidayController@create')->name('admin.public_holidays.create');
        Route::post('/public_holidays/store', 'PublicHolidayController@store')->middleware('admin.reauth')->name('admin.public_holidays.store');
        Route::get('/public_holidays/edit/{id}', 'PublicHolidayController@edit')->name('admin.public_holidays.edit');
        Route::delete('/public_holidays/destroy/{id}', 'PublicHolidayController@destroy')->middleware('admin.reauth')->whereNumber('id')->name('admin.public_holidays.destroy');
        Route::post('/public_holidays/update/{id}', 'PublicHolidayController@update')->middleware('admin.reauth')->whereNumber('id')->name('admin.public_holidays.update');
        Route::get('/public_holidays/massremove', 'PublicHolidayController@massremove')->middleware('admin.reauth')->name('admin.public_holidays.massremove');
        Route::post('/public_holidays/inactive/{id}', 'PublicHolidayController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.public_holidays.block');
        Route::post('/public_holidays/active/{id}', 'PublicHolidayController@active')->middleware('admin.reauth')->whereNumber('id')->name('admin.public_holidays.active');

        //Permission module


        Route::get('/modules/list', ['App\Http\Controllers\Admin\ModuleController','index'])->name('admin.Modules.index');
        Route::get('/modules/create', ['App\Http\Controllers\Admin\ModuleController','create'])->name('admin.Modules.create');
        Route::post('/modules/store', ['App\Http\Controllers\Admin\ModuleController','store'])->middleware('admin.reauth')->name('admin.Modules.store');
        Route::get('/modules/edit/{id}', ['App\Http\Controllers\Admin\ModuleController','edit'])->name('admin.Modules.edit');
        Route::delete('/modules/destroy/{id}', ['App\Http\Controllers\Admin\ModuleController','destroy'])->middleware('admin.reauth')->whereNumber('id')->name('admin.Modules.destroy');
        Route::post('/modules/update/{id}', ['App\Http\Controllers\Admin\ModuleController','update'])->middleware('admin.reauth')->whereNumber('id')->name('admin.Modules.update');
        Route::post('/modules/block/{id}', ['App\Http\Controllers\Admin\ModuleController','block'])->middleware('admin.reauth')->whereNumber('id')->name('admin.Modules.block');
        Route::post('/modules/active/{id}', ['App\Http\Controllers\Admin\ModuleController','active'])->middleware('admin.reauth')->whereNumber('id')->name('admin.Modules.active');
        Route::get('/admins/modules/massremove', ['App\Http\Controllers\Admin\ModuleController','massremove'])->middleware('admin.reauth')->name( 'admin.Modules.massremove');

        Route::get('/module-pages/list', ['App\Http\Controllers\Admin\ModulesPagesController','index'])->name('admin.ModulePages.index');
        Route::get('/module-pages/create', ['App\Http\Controllers\Admin\ModulesPagesController','create'])->name('admin.ModulePages.create');
        Route::post('/module-pages/store', ['App\Http\Controllers\Admin\ModulesPagesController','store'])->middleware('admin.reauth')->name('admin.ModulePages.store');
        Route::get('/module-pages/edit/{id}', ['App\Http\Controllers\Admin\ModulesPagesController','edit'])->name('admin.ModulePages.edit');
        Route::delete('/module-pages/destroy/{id}', ['App\Http\Controllers\Admin\ModulesPagesController','destroy'])->middleware('admin.reauth')->whereNumber('id')->name('admin.ModulePages.destroy');
        Route::post('/module-pages/update/{id}', ['App\Http\Controllers\Admin\ModulesPagesController','update'])->middleware('admin.reauth')->whereNumber('id')->name('admin.ModulePages.update');
        Route::post('/module-pages/block/{id}', ['App\Http\Controllers\Admin\ModulesPagesController','block'])->middleware('admin.reauth')->whereNumber('id')->name('admin.ModulePages.block');
        Route::post('/module-pages/active/{id}', ['App\Http\Controllers\Admin\ModulesPagesController','active'])->middleware('admin.reauth')->whereNumber('id')->name('admin.ModulePages.active');
        Route::get('/admins/module-pages/massremove', ['App\Http\Controllers\Admin\ModulesPagesController','ModulesPagesmassremove'])->middleware('admin.reauth')->name( 'admin.ModulePages.massremove');


        //End Permission module

      //EWT Brackets module

      Route::get('/ewt_brackets', 'EwtTaxBracketController@index')->name('admin.ewt_brackets.index');
      Route::get('/ewt_brackets/list', 'EwtTaxBracketController@list')->name('admin.ewt_brackets.list');
      Route::get('/ewt_brackets/create', 'EwtTaxBracketController@create')->name('admin.ewt_brackets.create');
      Route::post('/ewt_brackets/store', 'EwtTaxBracketController@store')->middleware('admin.reauth')->name('admin.ewt_brackets.store');
      Route::get('/ewt_brackets/edit/{id}', 'EwtTaxBracketController@edit')->name('admin.ewt_brackets.edit');
      Route::delete('/ewt_brackets/destroy/{id}', 'EwtTaxBracketController@destroy')->middleware('admin.reauth')->whereNumber('id')->name('admin.ewt_brackets.destroy');
      Route::post('/ewt_brackets/update/{id}', 'EwtTaxBracketController@update')->middleware('admin.reauth')->whereNumber('id')->name('admin.ewt_brackets.update');
      Route::get('/ewt_brackets/massremove', 'EwtTaxBracketController@massremove')->middleware('admin.reauth')->name('admin.ewt_brackets.massremove');
        
      //Support Categories module

      Route::get('/support-categories', 'SupportCategoryController@index')->name('admin.support_categories.index');
      Route::get('/support-categories/list', 'SupportCategoryController@list')->name('admin.support_categories.list');
      Route::get('/support-categories/create', 'SupportCategoryController@create')->name('admin.support_categories.create');
      Route::post('/support-categories/store', 'SupportCategoryController@store')->middleware('admin.reauth')->name('admin.support_categories.store');
      Route::get('/support-categories/edit/{id}', 'SupportCategoryController@edit')->name('admin.support_categories.edit');
      Route::delete('/support-categories/destroy/{id}', 'SupportCategoryController@destroy')->middleware('admin.reauth')->whereNumber('id')->name('admin.support_categories.destroy');
      Route::post('/support-categories/update/{id}', 'SupportCategoryController@update')->middleware('admin.reauth')->whereNumber('id')->name('admin.support_categories.update');
      Route::get('/support-categories/massremove', 'SupportCategoryController@massremove')->middleware('admin.reauth')->name('admin.support_categories.massremove');
      Route::post('/support-categories/block/{id}','SupportCategoryController@block')->middleware('admin.reauth')->whereNumber('id')->name('admin.support_categories.block');
      Route::post('/support-categories/active/{id}', 'SupportCategoryController@active')->middleware('admin.reauth')->whereNumber('id')->name('admin.support_categories.active');
      
      //Support module

      Route::get('/supports', 'SupportController@index')->name('admin.supports.index');
      Route::get('/supports/list', 'SupportController@list')->name('admin.supports.list');
      Route::get('/admin/supports/view/{id}', 'SupportController@view')->name('admin.supports.view');
      Route::post('/supports/update-ticket-status', 'SupportController@updateStatus')->name('admin.supports.updateStatus');
      Route::post('/supports/{id}/assign', 'SupportController@assignTicket')->name('admin.supports.assign');
      Route::get('/supports/chat/{support_id}', 'SupportChatController@index')->name('admin.support.chat');
      Route::post('/supports/chat/send-message', 'SupportChatController@sendMessage')->name('admin.chat.sendMessage');
      Route::get('supports/chat/messages/{support_id}', 'SupportChatController@fetchMessages')->name('admin.support.chat.fetchMessage');   // was the portal's name too: broke route:cache

      Route::post('supports/support-email-reply', 'SupportController@replyStore')->name('support.email.reply');
      // JSON list of email replies for a ticket — drives the live polling
      // on the support detail page.
      Route::get('supports/{ticket}/file/{key}', 'SupportController@file')->whereNumber('ticket')->name('admin.supports.file');
      Route::get('supports/{id}/messages-json', 'SupportController@fetchMessagesJson')->name('admin.supports.fetchMessagesJson');
      // Live unread counts for the sidebar nav badge + per-ticket badges.
      Route::get('supports/counts/json', 'SupportController@counts')->name('admin.supports.counts');

    });
    });
?>
