<?php

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

use App\ProjectRelevanceHistory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('info', function () {
    phpinfo();
});

Route::get('dev', function () {
    $object = App\RelevanceHistory::with('results')->get()->toArray();
    dd($object);
});

Route::get('email/resend', 'Auth\VerificationController@resend');

Auth::routes(['verify' => true]);

Route::get('demo-cabinet', 'DemoCabinetController@enter')->name('demo-cabinet.enter');
Route::post('demo-cabinet/exit', 'DemoCabinetController@exit')->name('demo-cabinet.exit')->middleware('auth');

Route::post('/validate-registration-form', 'Auth\RegisterController@validateData')->name('validate.registration.form');
Route::post('/validate-verify-code', 'Auth\VerificationController@validateVerifyCode')->name('validate.verify.code');
Route::post('email/verify/code', 'Auth\VerificationController@verifyCode')->name('verification.code');
Route::post('ym/goal-ack', 'YandexMetrikaGoalController@ack')->name('ym.goal.ack');

//Public method
Route::get('public/http-headers/{id}', 'PublicController@httpHeaders');
Route::get('public/share/relevance/{token}', 'RelevancePublicShareController@showProject')->name('relevance.public.share.view');
Route::get('public/share/relevance/{token}/history/{id}', 'RelevancePublicShareController@showHistory')->name('relevance.public.share.history');
Route::post('public/share/relevance/{token}/details', 'RelevancePublicShareController@getDetails')->name('relevance.public.share.details');
Route::get('public/share/relevance-check/{token}', 'RelevancePublicShareController@showCheck')->name('relevance.public.share.check');
Route::post('public/share/relevance-check/{token}/details', 'RelevancePublicShareController@getCheckDetails')->name('relevance.public.share.check.details');
Route::get('public/share/text-analyzer/{token}', 'TextAnalyzerPublicShareController@show')->name('text.analyzer.public.share.view');
Route::get('public/share/html-editor/{token}', 'HtmlEditorPublicShareController@show')->name('html.editor.public.share.view');
Route::get('public/share/site-monitoring/{token}', 'SiteMonitoringPublicShareController@show')->name('site.monitoring.public.share.view');
Route::get('public/share/domain-information/{token}', 'DomainInformationPublicShareController@show')->name('domain.information.public.share.view');
Route::get('public/share/monitoring-v2/{token}', 'MonitoringPublicShareController@show')->name('monitoring.public.share.view');
Route::get('public/share/site-audit/{token}', 'SiteAuditPublicShareController@show')->name('site-audit.public.share.view');
Route::get('public/share/site-audit/{token}/report/{code}', 'SiteAuditPublicShareController@showReport')->name('site-audit.public.share.report');
Route::get('public/share/site-audit/{token}/report/{code}/csv', 'SiteAuditPublicShareController@exportCsv')->name('site-audit.public.share.csv');
Route::get('public/share/site-audit/{token}/report/{code}/xlsx', 'SiteAuditPublicShareController@exportReportXlsx')->name('site-audit.public.share.report.xlsx');
Route::get('public/share/site-audit/{token}/xlsx', 'SiteAuditPublicShareController@exportCrawlXlsx')->name('site-audit.public.share.xlsx');
Route::get('public/share/site-audit/{token}/docx', 'SiteAuditPublicShareController@exportCrawlDocx')->name('site-audit.public.share.docx');
Route::get('public/share/esenin-text-check/{token}', 'EseninTextCheckPublicShareController@show')->name('esenin.text.check.public.share.view');
Route::get('r/{token}', 'SeoReportsPublicController@show')->name('seo-reports.public')->where('token', '[A-Za-z0-9]+');
Route::post('r/{token}/pin', 'SeoReportsPublicController@unlock')->name('seo-reports.public.unlock')->where('token', '[A-Za-z0-9]+');
Route::get('r/{token}/present', 'SeoReportsPublicController@present')->name('seo-reports.public.present')->where('token', '[A-Za-z0-9]+');
Route::post('r/{token}/approve', 'SeoReportsPublicController@approve')->name('seo-reports.public.approve')->where('token', '[A-Za-z0-9]+');
Route::post('r/{token}/react', 'SeoReportsPublicController@react')->name('seo-reports.public.react')->where('token', '[A-Za-z0-9]+');
// HTML-превью пресетов: только демо-данные, без auth (иначе Simple Browser / новая вкладка = белый редирект на login)
Route::get('reports/presets/{preset}/demo', 'SeoReportsController@presetDemo')
    ->name('pages.seo-reports.preset-demo')
    ->where('preset', 'seo_only|seo_ads|complex');
// Старый URL модуля → /reports (301)
Route::get('seo-reports/{path?}', static function ($path = null) {
    $target = '/reports';
    if (is_string($path) && $path !== '') {
        $target .= '/' . ltrim($path, '/');
    }
    $qs = request()->getQueryString();
    if (is_string($qs) && $qs !== '') {
        $target .= '?' . $qs;
    }

    return redirect($target, 301);
})->where('path', '.*');
// Старый URL модуля → /checklist (301)
Route::get('seo-checklist/{path?}', static function ($path = null) {
    $target = '/checklist';
    if (is_string($path) && $path !== '') {
        $target .= '/' . ltrim($path, '/');
    }
    $qs = request()->getQueryString();
    if (is_string($qs) && $qs !== '') {
        $target .= '?' . $qs;
    }

    return redirect($target, 301);
})->where('path', '.*');
Route::post('/balance-add/result', 'BalanceAddController@result')->name('balance.add.result');
Route::get('/email/open/trigger/{token}.png', 'TriggerCampaignEmailOpenController@pixel')->name('email.trigger.open');
Route::get('/personal-data/ru', 'AccessController@getRuPersonalData');
Route::get('/personal-data/en', 'AccessController@getEnPersonalData');
Route::get('/privacy-policy/ru', 'AccessController@getRuPrivacyPolicy');
Route::get('/privacy-policy/en', 'AccessController@getEnPrivacyPolicy');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('test', 'TestController@index')->name('test');

    Route::get('/', 'HomeController@index')->name('home');
    Route::get('/home/variant-2', 'HomeController@variant2')->name('home.variant2');
    Route::get('/home/variant-3', 'HomeController@variant3')->name('home.variant3');
    Route::get('/home/variant-4', 'HomeController@variant4')->name('home.variant4');
    Route::post('/home/sites/archive', 'HomeController@archiveUserSite')->name('home.sites.archive');
    Route::post('/home/sites/hide', 'HomeController@hideUserSite')->name('home.sites.hide');
    Route::post('/home/sites/restore', 'HomeController@restoreUserSite')->name('home.sites.restore');
    Route::post('/home/sites/columns', 'HomeController@saveSitesColumns')->name('home.sites.columns');
    Route::get('/home/sites/visits', 'HomeController@sitesVisits')->name('home.sites.visits');
    Route::get('/home/sites/fragment', 'HomeController@sitesFragment')->name('home.sites.fragment');
    Route::get('/home/module-counts', 'HomeController@moduleCounts')->name('home.module-counts');
    Route::get('/home/seo-checklist-due', 'HomeController@seoChecklistDueFragment')->name('home.seo-checklist-due');

    Route::get('/yandex-metrika/connect', 'YandexMetrikaController@connect')->name('yandex-metrika.connect');
    Route::get('/yandex-metrika/callback', 'YandexMetrikaController@callback')->name('yandex-metrika.callback');
    Route::get('/yandex-metrika/status', 'YandexMetrikaController@status')->name('yandex-metrika.status');
    Route::get('/yandex-metrika/counters', 'YandexMetrikaController@counters')->name('yandex-metrika.counters');
    Route::get('/yandex-metrika/binding', 'YandexMetrikaController@binding')->name('yandex-metrika.binding');
    Route::post('/yandex-metrika/bind', 'YandexMetrikaController@bind')->name('yandex-metrika.bind');
    Route::post('/yandex-metrika/unbind', 'YandexMetrikaController@unbind')->name('yandex-metrika.unbind');
    Route::post('/yandex-metrika/disconnect', 'YandexMetrikaController@disconnect')->name('yandex-metrika.disconnect');

    Route::get('/yandex-webmaster/connect', 'YandexWebmasterController@connect')->name('yandex-webmaster.connect');
    Route::get('/yandex-webmaster/callback', 'YandexWebmasterController@callback')->name('yandex-webmaster.callback');
    Route::get('/yandex-webmaster/status', 'YandexWebmasterController@status')->name('yandex-webmaster.status');
    Route::get('/yandex-webmaster/hosts', 'YandexWebmasterController@hosts')->name('yandex-webmaster.hosts');
    Route::get('/yandex-webmaster/binding', 'YandexWebmasterController@binding')->name('yandex-webmaster.binding');
    Route::post('/yandex-webmaster/bind', 'YandexWebmasterController@bind')->name('yandex-webmaster.bind');
    Route::post('/yandex-webmaster/unbind', 'YandexWebmasterController@unbind')->name('yandex-webmaster.unbind');
    Route::post('/yandex-webmaster/disconnect', 'YandexWebmasterController@disconnect')->name('yandex-webmaster.disconnect');

    Route::get('/google-search-console/connect', 'GoogleSearchConsoleController@connect')->name('google-search-console.connect');
    Route::get('/google-search-console/callback', 'GoogleSearchConsoleController@callback')->name('google-search-console.callback');
    Route::get('/google-search-console/status', 'GoogleSearchConsoleController@status')->name('google-search-console.status');
    Route::get('/google-search-console/properties', 'GoogleSearchConsoleController@properties')->name('google-search-console.properties');
    Route::get('/google-search-console/binding', 'GoogleSearchConsoleController@binding')->name('google-search-console.binding');
    Route::post('/google-search-console/bind', 'GoogleSearchConsoleController@bind')->name('google-search-console.bind');
    Route::post('/google-search-console/unbind', 'GoogleSearchConsoleController@unbind')->name('google-search-console.unbind');
    Route::post('/google-search-console/disconnect', 'GoogleSearchConsoleController@disconnect')->name('google-search-console.disconnect');

    Route::resource('main-projects', 'MainProjectsController');
    Route::get('/main-projects/statistics/{project}', 'MainProjectsController@statistics')->name('main-projects.statistics');
    Route::get('/get-click-actions/{id}', 'MainProjectsController@actions');
    Route::post('/get-statistic-modules', 'MainProjectsController@statisticsModules')->name('get.statistics.modules');
    Route::get('/modules-statistics/', 'MainProjectsController@moduleVisitStatistics')->name('statistics.modules');
    Route::post('/update-statistics', 'PublicController@updateStatistics')->name('update.statistics');

    Route::get('users/{id}/login', 'UsersController@login')->name('users.login');
    Route::get('/get-verified-users/{type}', 'UsersController@getFile')->name('get.verified.users');
    Route::get('/visit-statistics/{user}', 'UsersController@visitStatistics')->name('visit.statistics');
    Route::post('/user-actions-history', 'UsersController@userActionsHistory')->name('user.actions.history');
    Route::post('/project-actions-history', 'MainProjectsController@actionsHistory')->name('module.actions.history');
    Route::get('/get-data-range-visit-statistics/{user}', 'UsersController@getDateRangeVisitStatistics')->name('visit.statistics.date.range');
    Route::get('/get-data-range-module-statistics/{project}', 'MainProjectsController@getDateRangeModuleStatistics');
    Route::post('/get-filtered-users', 'UsersController@filterExportsUsers')->name('filter.exports.users');
    Route::get('/visits-statistics/', 'UsersController@userVisitStatistics')->name('users.statistics');
    Route::post('users/tariff', 'UsersController@storeTariff')->name('users.tariff');
    Route::get('users/search-emails', 'UsersController@searchEmails')->name('users.search-emails');

    Route::get('monitoring/admin/stale-schedules/list', 'MonitoringAdminController@staleSchedulesList')->name('monitoring.admin.stale-schedules.list');
    Route::post('monitoring/admin/stale-schedules/disable', 'MonitoringAdminController@disableStaleSchedules')->name('monitoring.admin.stale-schedules.disable');
    Route::post('users/storage-footprint/refresh', 'UsersController@refreshStorageFootprint')->name('users.storage-footprint.refresh');
    Route::get('users/{user}/storage-footprint', 'UsersController@userStorageFootprint')->name('users.storage-footprint.show');
    Route::post('users/inactive-purge/preview', 'UsersController@inactivePurgePreview')->name('users.inactive-purge.preview');
    Route::post('users/inactive-purge', 'UsersController@inactivePurge')->name('users.inactive-purge');
    Route::resource('users', 'UsersController');

    Route::post('/manage-access/assignPermission', 'ManageAccessController@assignPermission');
    Route::get('manage-access/destroy/{id}/where/{type}', 'ManageAccessController@destroy');
    Route::resource('manage-access', 'ManageAccessController')->only([
        'index', 'store', 'update'
    ]);

    Route::get('/admin/notifications', 'NotificationsAdminController@index')->name('admin.notifications.index');
    Route::post('/admin/notifications/test/telegram', 'NotificationsAdminController@testTelegram')->name('admin.notifications.test.telegram');
    Route::post('/admin/notifications/test/email', 'NotificationsAdminController@testEmail')->name('admin.notifications.test.email');
    Route::get('/admin/notifications/preview/modal/{eventId}', 'NotificationsAdminController@previewModal')->name('admin.notifications.preview.modal');
    Route::get('/admin/notifications/preview/email/{eventId}', 'NotificationsAdminController@previewEmail')->name('admin.notifications.preview.email');

    Route::get('/admin/database', 'DatabaseAdminController@index')->name('admin.database.index');
    Route::get('/admin/database/preview/{table}', 'DatabaseAdminController@previewRows')->name('admin.database.preview');
    Route::post('/admin/database/refresh', 'DatabaseAdminController@refresh')->name('admin.database.refresh');
    Route::post('/admin/database/probe-dates', 'DatabaseAdminController@probeDates')->name('admin.database.probe-dates');
    Route::post('/admin/database/clear/{table}', 'DatabaseAdminController@clearTable')->name('admin.database.clear');
    Route::post('/admin/database/optimize/{table}', 'DatabaseAdminController@optimizeTable')->name('admin.database.optimize');
    Route::get('/admin/database/optimize/{table}/status', 'DatabaseAdminController@optimizeStatus')->name('admin.database.optimize.status');

    Route::get('/admin/queues', 'QueueAdminController@index')->name('admin.queue.index');
    Route::post('/admin/queues/refresh', 'QueueAdminController@refresh')->name('admin.queue.refresh');
    Route::post('/admin/queues/cancel-cluster', 'QueueAdminController@cancelCluster')->name('admin.queue.cancel-cluster');
    Route::post('/admin/queues/purge', 'QueueAdminController@purgeQueue')->name('admin.queue.purge');
    Route::post('/admin/queues/delete-job', 'QueueAdminController@deleteJob')->name('admin.queue.delete-job');
    Route::post('/admin/queues/cancel-monitoring-report', 'QueueAdminController@cancelMonitoringReport')->name('admin.queue.cancel-monitoring-report');
    Route::post('/admin/queues/purge-orphan-clusters', 'QueueAdminController@purgeOrphanClusters')->name('admin.queue.purge-orphan-clusters');

    Route::get('/admin/supervisor', 'SupervisorAdminController@index')->name('admin.supervisor.index');
    Route::post('/admin/supervisor/action', 'SupervisorAdminController@action')->name('admin.supervisor.action');
    Route::post('/admin/supervisor/action-all', 'SupervisorAdminController@actionAll')->name('admin.supervisor.action-all');

    Route::get('/admin/xml-providers', 'XmlProvidersAdminController@index')->name('admin.xml-providers.index');
    Route::post('/admin/xml-providers/refresh', 'XmlProvidersAdminController@refresh')->name('admin.xml-providers.refresh');

    Route::get('/admin/ai-providers', 'AiProvidersAdminController@index')->name('admin.ai-providers.index');
    Route::put('/admin/ai-providers', 'AiProvidersAdminController@update')->name('admin.ai-providers.update');

    // Маркетинг сайта (titlo.ru): план, задачи, контент-план с ТЗ — только Super Admin / admin (middleware в контроллере)
    Route::get('/admin/marketing', 'MarketingAdminController@index')->name('admin.marketing.index');
    Route::get('/admin/marketing/stages/create', 'MarketingAdminController@createStage')->name('admin.marketing.stages.create');
    Route::post('/admin/marketing/stages', 'MarketingAdminController@storeStage')->name('admin.marketing.stages.store');
    Route::get('/admin/marketing/stages/{id}/edit', 'MarketingAdminController@editStage')->where('id', '[0-9]+')->name('admin.marketing.stages.edit');
    Route::put('/admin/marketing/stages/{id}', 'MarketingAdminController@updateStage')->where('id', '[0-9]+')->name('admin.marketing.stages.update');
    Route::delete('/admin/marketing/stages/{id}', 'MarketingAdminController@destroyStage')->where('id', '[0-9]+')->name('admin.marketing.stages.destroy');
    Route::get('/admin/marketing/tasks/create', 'MarketingAdminController@createTask')->name('admin.marketing.tasks.create');
    Route::post('/admin/marketing/tasks', 'MarketingAdminController@storeTask')->name('admin.marketing.tasks.store');
    Route::get('/admin/marketing/tasks/{id}/edit', 'MarketingAdminController@editTask')->where('id', '[0-9]+')->name('admin.marketing.tasks.edit');
    Route::put('/admin/marketing/tasks/{id}', 'MarketingAdminController@updateTask')->where('id', '[0-9]+')->name('admin.marketing.tasks.update');
    Route::patch('/admin/marketing/tasks/{id}/status', 'MarketingAdminController@updateTaskStatus')->where('id', '[0-9]+')->name('admin.marketing.tasks.status');
    Route::delete('/admin/marketing/tasks/{id}', 'MarketingAdminController@destroyTask')->where('id', '[0-9]+')->name('admin.marketing.tasks.destroy');
    Route::get('/admin/marketing/content', 'MarketingAdminController@content')->name('admin.marketing.content');
    Route::get('/admin/marketing/content/create', 'MarketingAdminController@createContent')->name('admin.marketing.content.create');
    Route::post('/admin/marketing/content', 'MarketingAdminController@storeContent')->name('admin.marketing.content.store');
    Route::post('/admin/marketing/content/import', 'MarketingAdminController@importContent')->name('admin.marketing.content.import');
    Route::get('/admin/marketing/content/{id}/edit', 'MarketingAdminController@editContent')->where('id', '[0-9]+')->name('admin.marketing.content.edit');
    Route::put('/admin/marketing/content/{id}', 'MarketingAdminController@updateContent')->where('id', '[0-9]+')->name('admin.marketing.content.update');
    Route::delete('/admin/marketing/content/{id}', 'MarketingAdminController@destroyContent')->where('id', '[0-9]+')->name('admin.marketing.content.destroy');

    Route::get('/admin/finance', 'FinanceAdminController@index')->name('admin.finance.index');
    Route::get('/admin/finance/users-search', 'FinanceAdminController@searchUsers')->name('admin.finance.users-search');
    Route::get('/admin/finance/companies', 'FinanceAdminController@companies')->name('admin.finance.companies');
    Route::get('/admin/finance/invoices', 'FinanceAdminController@invoices')->name('admin.finance.invoices');
    Route::post('/admin/finance/credit', 'FinanceAdminController@credit')->name('admin.finance.credit');
    Route::post('/admin/finance/promo', 'FinanceAdminController@storePromo')->name('admin.finance.promo.store');
    Route::put('/admin/finance/promo/{promoCode}', 'FinanceAdminController@updatePromo')->name('admin.finance.promo.update');
    Route::patch('/admin/finance/promo/{promoCode}/toggle', 'FinanceAdminController@togglePromo')->name('admin.finance.promo.toggle');
    Route::post('/admin/finance/promo/simulate', 'FinanceAdminController@simulateTopUp')->name('admin.finance.promo.simulate');
    Route::put('/admin/finance/trigger/{triggerCampaign}', 'FinanceAdminController@updateTriggerCampaign')->name('admin.finance.trigger.update');
    Route::patch('/admin/finance/trigger/{triggerCampaign}/toggle', 'FinanceAdminController@toggleTriggerCampaign')->name('admin.finance.trigger.toggle');
    Route::patch('/admin/finance/trigger/{triggerCampaign}/pause', 'FinanceAdminController@pauseTriggerCampaign')->name('admin.finance.trigger.pause');
    Route::patch('/admin/finance/trigger/{triggerCampaign}/resume', 'FinanceAdminController@resumeTriggerCampaign')->name('admin.finance.trigger.resume');
    Route::post('/admin/finance/trigger/{triggerCampaign}/test', 'FinanceAdminController@testTriggerCampaign')->name('admin.finance.trigger.test');
    Route::get('/admin/finance/trigger/{triggerCampaign}/stats', 'FinanceAdminController@triggerCampaignStats')->name('admin.finance.trigger.stats');

    Route::get('/admin/smtp', 'SmtpAdminController@index')->name('admin.smtp.index');
    Route::put('/admin/smtp', 'SmtpAdminController@update')->name('admin.smtp.update');
    Route::post('/admin/smtp/import-env', 'SmtpAdminController@importFromEnv')->name('admin.smtp.import-env');
    Route::post('/admin/smtp/test-email', 'SmtpAdminController@testEmail')->name('admin.smtp.test-email');

    Route::get('/admin/telegram-proxy', 'TelegramProxyAdminController@index')->name('admin.telegram-proxy.index');
    Route::post('/admin/telegram-proxy/proxies', 'TelegramProxyAdminController@storeProxy')->name('admin.telegram-proxy.proxies.store');
    Route::put('/admin/telegram-proxy/proxies/{id}', 'TelegramProxyAdminController@updateProxy')->name('admin.telegram-proxy.proxies.update');
    Route::delete('/admin/telegram-proxy/proxies/{id}', 'TelegramProxyAdminController@destroyProxy')->name('admin.telegram-proxy.proxies.destroy');
    Route::post('/admin/telegram-proxy/import-env', 'TelegramProxyAdminController@importFromEnv')->name('admin.telegram-proxy.import-env');
    Route::post('/admin/telegram-proxy/refresh', 'TelegramProxyAdminController@refreshStatus')->name('admin.telegram-proxy.refresh');
    Route::post('/admin/telegram-proxy/test-notify', 'TelegramProxyAdminController@testNotify')->name('admin.telegram-proxy.test-notify');
    Route::post('/admin/telegram-proxy/test-backlink', 'TelegramProxyAdminController@testBacklink')->name('admin.telegram-proxy.test-backlink');
    Route::post('/admin/telegram-proxy/clear-debug', 'TelegramProxyAdminController@clearDebugLog')->name('admin.telegram-proxy.clear-debug');

    Route::resource('tariff-settings', 'TariffSettingsController');
    Route::get('tariff-setting-values/{id}/create', 'TariffSettingValuesController@create')->name('tariff-setting-values.create');
    Route::resource('tariff-setting-values', 'TariffSettingValuesController')->except([
        'create', 'index', 'show',
    ]);

    Route::get('/meta-tags/tags-options', 'MetaTagsController@tagsOptions');
    Route::delete('/meta-tags/history/{id}', 'MetaTagsController@destroyHistory')->name('meta.history.delete');
    Route::get('/meta-tags/history/{id}/compare/{id_compare}/export/', 'MetaTagsController@exportCompare')->name('meta.history.export_compare');
    Route::get('/meta-tags/history/{id}/export/', 'MetaTagsController@export')->name('meta.history.export');
    Route::post('/meta-tags/export', 'MetaTagsController@exportForm')->name('meta.exportForm');
    Route::post('/meta-tags/get', 'MetaTagsController@getMetaTags');
    Route::put('/meta-tags/histories/ideal/{id}', 'MetaTagsController@updateHistoriesIdeal');
    Route::patch('/meta-tags/histories/{id}', 'MetaTagsController@storeHistories');
    Route::get('/meta-tags/histories/{id}', 'MetaTagsController@showHistories');
    Route::get('/meta-tags/history/{id}/compare/{id_compare}', 'MetaTagsController@showHistoryCompare')->name('meta.history.compare');
    Route::get('/meta-tags/history/{id}/data', 'MetaTagsController@historyData')->name('meta.history.data');
    Route::get('/meta-tags/history/{id}', 'MetaTagsController@showHistory');
    Route::get('/meta-tags/getTariffMetaTagsPages', 'MetaTagsController@getTariffMetaTagsPages');
    Route::get('/meta-tags/projects', 'MetaTagsController@projectsForUser')->name('meta-tags.projects');
    Route::match(['get', 'post'], '/meta-tags/settings', 'MetaTagsController@settings')->name('meta-tags.settings')->middleware(['role:Super Admin|admin']);
    Route::redirect('/meta-tags/statistic', '/meta-tags/settings#cabinet-mt-admin-registry', 301)->middleware(['role:Super Admin|admin']);
    Route::resource('meta-tags', 'MetaTagsController');

    Route::patch('profile/notifications', 'ProfilesController@updateNotifications')->name('profile.notifications.update');
    Route::get('profile/', 'ProfilesController@index')->name('profile.index');
    Route::post('profile/', 'ProfilesController@update')->name('profile.update');
    Route::patch('profile/', 'ProfilesController@password')->name('profile.password');

    Route::get('integration/api-keys', 'IntegrationApiKeysController@index')->name('integration.api-keys.index');
    Route::post('integration/api-keys', 'IntegrationApiKeysController@store')->name('integration.api-keys.store');
    Route::post('integration/api-keys/{id}/priority', 'IntegrationApiKeysController@updatePriority')->name('integration.api-keys.priority');
    Route::delete('integration/api-keys/{id}', 'IntegrationApiKeysController@destroy')
        ->name('integration.api-keys.destroy')
        ->where('id', '[0-9]+');
    Route::get('test-telegram-notify', 'ProfilesController@testTelegramNotify')->name('profile.test-telegram-notify');
    Route::post('profile/telegram-connect-prompt/snooze', 'ProfilesController@snoozeTelegramConnectPrompt')
        ->name('profile.telegram-connect-prompt.snooze');
    Route::post('profile/monitoring-schedule-paid-prompt/snooze', 'ProfilesController@snoozeMonitoringSchedulePaidPrompt')
        ->name('profile.monitoring-schedule-paid-prompt.snooze');

    Route::get('support', 'SupportTicketController@index')->name('support.index');
    Route::get('support/create', 'SupportTicketController@create')->name('support.create');
    Route::post('support', 'SupportTicketController@store')->name('support.store');
    Route::post('support/module-feedback', 'SupportTicketController@storeModuleFeedback')->name('support.module-feedback');
    Route::get('support/{ticket}', 'SupportTicketController@show')->name('support.show');
    Route::post('support/{ticket}/messages', 'SupportTicketController@storeMessage')->name('support.messages.store');
    Route::patch('support/{ticket}/close', 'SupportTicketController@close')->name('support.close');
    Route::patch('support/{ticket}/reopen', 'SupportTicketController@reopen')->name('support.reopen');

    Route::get('ideas', 'FeatureIdeaController@index')->name('ideas.index');
    Route::get('ideas/create', 'FeatureIdeaController@create')->name('ideas.create');
    Route::post('ideas', 'FeatureIdeaController@store')->name('ideas.store');
    Route::post('ideas/{idea}/vote', 'FeatureIdeaController@vote')->name('ideas.vote');
    Route::post('ideas/{idea}/approve', 'FeatureIdeaController@approve')->name('ideas.approve');
    Route::post('ideas/{idea}/reject', 'FeatureIdeaController@reject')->name('ideas.reject');

    Route::get('description/{description}/edit/{position?}', 'DescriptionController@edit')->name('description.edit');
    Route::patch('description/{description}', 'DescriptionController@update')->name('description.update');


    Route::get('duplicates/{quantity?}', "PagesController@duplicates")->name('pages.duplicates')->middleware('permission:Duplicates');
    Route::get('keyword-generator', "PagesController@keywordGenerator")->name('pages.keyword')->middleware('permission:Keyword generator');
    Route::get('utm-marks', "PagesController@utmMarks")->name('pages.utm')->middleware('permission:Utm marks');
    Route::get('roi-calculator', "PagesController@roiCalculator")->name('pages.roi')->middleware('permission:Roi calculator');

    Route::get('http-headers/settings', "PagesController@httpHeadersSettings")->name('pages.headers.settings')->middleware(['role:Super Admin|admin']);
    Route::get('http-headers/{url?}', "PagesController@httpHeaders")->name('pages.headers')->middleware('permission:Http headers');

    Route::get('index-check', 'IndexCheckController@index')->name('pages.index-check')->middleware('permission:Index check');

    Route::get('site-audit', 'SiteAuditController@index')->name('pages.site-audit')->middleware('permission:Site audit');
    Route::get('site-audit/copy', 'SiteAuditFindingCopyController@index')->name('pages.site-audit.copy')->middleware('permission:Site audit');
    Route::post('site-audit/copy/{code}', 'SiteAuditFindingCopyController@update')->name('pages.site-audit.copy.update')->middleware('permission:Site audit');
    Route::get('site-audit/admin', 'SiteAuditAdminController@index')->name('pages.site-audit.admin')->middleware(['permission:Site audit', 'role:Super Admin|admin']);
    Route::post('site-audit/admin/settings', 'SiteAuditAdminController@updateSettings')->name('pages.site-audit.admin.settings')->middleware(['permission:Site audit', 'role:Super Admin|admin']);
    Route::post('site-audit/admin/promote', 'SiteAuditAdminController@promoteWaiting')->name('pages.site-audit.admin.promote')->middleware(['permission:Site audit', 'role:Super Admin|admin']);
    Route::post('site-audit/start', 'SiteAuditController@start')->name('pages.site-audit.start')->middleware('permission:Site audit');
    Route::delete('site-audit/project/{id}', 'SiteAuditController@destroyProject')->name('pages.site-audit.project.destroy')->middleware('permission:Site audit');
    Route::post('site-audit/project/{id}/settings', 'SiteAuditController@saveProjectSettings')->name('pages.site-audit.project.settings')->middleware('permission:Site audit');
    Route::post('site-audit/project/{id}/team', 'SiteAuditController@assignProjectTeam')->name('pages.site-audit.project.team')->middleware('permission:Site audit');
    Route::post('site-audit/project/{id}/schedule', 'SiteAuditController@saveSchedule')->name('pages.site-audit.schedule')->middleware('permission:Site audit');
    Route::post('site-audit/project/{id}/run-now', 'SiteAuditController@runProjectNow')->name('pages.site-audit.project.run-now')->middleware('permission:Site audit');
    Route::post('site-audit/project/{id}/checklist-link', 'SiteAuditController@saveChecklistLink')->name('pages.site-audit.checklist-link')->middleware('permission:Site audit');
    Route::post('site-audit/project/{id}/checklist-sync', 'SiteAuditController@syncChecklistNow')->name('pages.site-audit.checklist-sync')->middleware('permission:Site audit');
    Route::post('site-audit/checklist-bulk/preview', 'SiteAuditController@checklistBulkPreview')->name('pages.site-audit.checklist-bulk.preview')->middleware('permission:Site audit');
    Route::post('site-audit/checklist-bulk', 'SiteAuditController@checklistBulkApply')->name('pages.site-audit.checklist-bulk')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}', 'SiteAuditController@showCrawl')->name('pages.site-audit.crawl.show')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/repeat', 'SiteAuditController@repeatCrawl')->name('pages.site-audit.crawl.repeat')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/continue', 'SiteAuditController@continueCrawl')->name('pages.site-audit.crawl.continue')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/cancel', 'SiteAuditController@cancelCrawl')->name('pages.site-audit.crawl.cancel')->middleware('permission:Site audit');
    Route::delete('site-audit/crawl/{id}', 'SiteAuditController@destroyCrawl')->name('pages.site-audit.crawl.destroy')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/share', 'SiteAuditController@createShare')->name('pages.site-audit.share.create')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/share/revoke', 'SiteAuditController@revokeShare')->name('pages.site-audit.share.revoke')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/action-plan', 'SiteAuditController@generateActionPlan')->name('pages.site-audit.action-plan.generate')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/action-plan/toggle', 'SiteAuditController@toggleActionPlanItem')->name('pages.site-audit.action-plan.toggle')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/plagiarism/start', 'SiteAuditController@startExternalPlagiarism')->name('pages.site-audit.plagiarism.start')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/plagiarism/status', 'SiteAuditController@externalPlagiarismStatus')->name('pages.site-audit.plagiarism.status')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/plagiarism/candidates', 'SiteAuditController@plagiarismCandidates')->name('pages.site-audit.plagiarism.candidates')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/relevance/rows', 'SiteAuditController@relevanceRows')->name('pages.site-audit.relevance.rows')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/status', 'SiteAuditController@crawlStatus')->name('pages.site-audit.crawl.status')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/probe', 'SiteAuditController@runProbe')->name('pages.site-audit.probe.run')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/report/index_count_mismatch/extra', 'SiteAuditController@exportIndexExtraUrls')->name('pages.site-audit.report.index-extra')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/report/{code}', 'SiteAuditController@showReport')->name('pages.site-audit.report.show')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/report/{code}/csv', 'SiteAuditController@exportReportCsv')->name('pages.site-audit.report.csv')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/report/{code}/xlsx', 'SiteAuditController@exportReportXlsx')->name('pages.site-audit.report.xlsx')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/xlsx', 'SiteAuditController@exportCrawlXlsx')->name('pages.site-audit.crawl.xlsx')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/docx', 'SiteAuditController@exportCrawlDocx')->name('pages.site-audit.crawl.docx')->middleware('permission:Site audit');
    Route::get('site-audit/crawl/{id}/diff', 'SiteAuditController@showDiff')->name('pages.site-audit.crawl.diff')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/ignore', 'SiteAuditController@ignoreFinding')->name('pages.site-audit.ignore')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/ignore/restore', 'SiteAuditController@restoreIgnore')->name('pages.site-audit.ignore.restore')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/ignore/bulk', 'SiteAuditController@bulkIgnoreFindings')->name('pages.site-audit.ignore.bulk')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/recheck', 'SiteAuditController@recheckFinding')->name('pages.site-audit.recheck')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/note', 'SiteAuditController@saveFindingNote')->name('pages.site-audit.note')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/note/clear', 'SiteAuditController@clearFindingNote')->name('pages.site-audit.note.clear')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/note/clear-pattern', 'SiteAuditController@clearPatternNote')->name('pages.site-audit.note.clear-pattern')->middleware('permission:Site audit');
    Route::post('site-audit/crawl/{id}/note/bulk-fixed', 'SiteAuditController@bulkMarkFixedFindings')->name('pages.site-audit.note.bulk-fixed')->middleware('permission:Site audit');

    Route::get('reports', 'SeoReportsController@index')->name('pages.seo-reports')->middleware('permission:SEO Reports');
    Route::get('reports/templates', 'SeoReportsController@templates')->name('pages.seo-reports.templates')->middleware('permission:SEO Reports');
    Route::post('reports/templates', 'SeoReportsController@storeTemplate')->name('pages.seo-reports.templates.store')->middleware('permission:SEO Reports');
    Route::get('reports/templates/{id}/edit', 'SeoReportsController@editTemplate')->name('pages.seo-reports.templates.edit')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::get('reports/templates/{id}/demo', 'SeoReportsController@templateDemo')->name('pages.seo-reports.templates.demo')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports/templates/{id}', 'SeoReportsController@updateTemplate')->name('pages.seo-reports.templates.update')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports/templates/{id}/duplicate', 'SeoReportsController@duplicateTemplate')->name('pages.seo-reports.templates.duplicate')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports/templates/{id}/delete', 'SeoReportsController@destroyTemplate')->name('pages.seo-reports.templates.destroy')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports', 'SeoReportsController@store')->name('pages.seo-reports.store')->middleware('permission:SEO Reports');
    Route::post('reports/batch-generate', 'SeoReportsController@batchGenerate')->name('pages.seo-reports.batch')->middleware('permission:SEO Reports');
    Route::post('reports/demo', 'SeoReportsController@createDemo')->name('pages.seo-reports.demo')->middleware('permission:SEO Reports');
    Route::get('reports/{id}', 'SeoReportsController@show')->name('pages.seo-reports.show')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::get('reports/{id}/settings', 'SeoReportsController@settings')->name('pages.seo-reports.settings')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports/{id}/settings', 'SeoReportsController@updateSettings')->name('pages.seo-reports.settings.update')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports/{id}/share', 'SeoReportsController@share')->name('pages.seo-reports.share')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports/{id}/unshare', 'SeoReportsController@unshare')->name('pages.seo-reports.unshare')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports/{id}/assign-team', 'SeoReportsController@assignTeam')->name('pages.seo-reports.assign-team')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports/{id}/reports', 'SeoReportsController@storeReport')->name('pages.seo-reports.reports.store')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::get('reports/{id}/reports/{reportId}', 'SeoReportsController@showReport')->name('pages.seo-reports.report')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::get('reports/{id}/reports/{reportId}/status', 'SeoReportsController@reportStatus')->name('pages.seo-reports.report.status')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::get('reports/{id}/reports/{reportId}/pdf', 'SeoReportsController@pdf')->name('pages.seo-reports.report.pdf')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::get('reports/{id}/reports/{reportId}/docx', 'SeoReportsController@docx')->name('pages.seo-reports.report.docx')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::get('reports/{id}/reports/{reportId}/pack', 'SeoReportsController@downloadPack')->name('pages.seo-reports.report.pack')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::post('reports/{id}/reports/{reportId}/email', 'SeoReportsController@sendEmail')->name('pages.seo-reports.report.email')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::post('reports/{id}/reports/{reportId}/regenerate', 'SeoReportsController@regenerate')->name('pages.seo-reports.report.regenerate')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::post('reports/{id}/reports/{reportId}/publish', 'SeoReportsController@publish')->name('pages.seo-reports.report.publish')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::post('reports/{id}/reports/{reportId}/clone', 'SeoReportsController@cloneReport')->name('pages.seo-reports.report.clone')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::get('reports/{id}/reports/{reportId}/positions.csv', 'SeoReportsController@positionsCsv')->name('pages.seo-reports.report.positions-csv')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::post('reports/{id}/reports/{reportId}/texts', 'SeoReportsController@updateTexts')->name('pages.seo-reports.report.texts')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::post('reports/{id}/reports/{reportId}/share', 'SeoReportsController@updateShare')->name('pages.seo-reports.report.share')->middleware('permission:SEO Reports')->where(['id' => '[0-9]+', 'reportId' => '[0-9]+']);
    Route::get('reports/{id}/compare', 'SeoReportsController@compare')->name('pages.seo-reports.compare')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports/{id}/archive', 'SeoReportsController@archive')->name('pages.seo-reports.archive')->middleware('permission:SEO Reports')->where('id', '[0-9]+');
    Route::post('reports/{id}/restore', 'SeoReportsController@restore')->name('pages.seo-reports.restore')->middleware('permission:SEO Reports')->where('id', '[0-9]+');

    Route::get('checklist', 'SeoChecklistController@index')->name('pages.seo-checklist')->middleware('permission:SEO Checklist');
    Route::post('checklist', 'SeoChecklistController@store')->name('pages.seo-checklist.store')->middleware('permission:SEO Checklist');
    Route::get('checklist/my-tasks', 'SeoChecklistController@myTasks')->name('pages.seo-checklist.my-tasks')->middleware('permission:SEO Checklist');
    Route::get('checklist/plan-items/{itemId}/panels', 'SeoChecklistController@planItemPanels')->name('pages.seo-checklist.plan-item.panels')->middleware('permission:SEO Checklist')->where('itemId', '[0-9]+');
    Route::get('checklist/review', 'SeoChecklistController@reviewQueue')->name('pages.seo-checklist.review')->middleware('permission:SEO Checklist');
    Route::get('checklist/chronicle', 'SeoChecklistController@chronicle')->name('pages.seo-checklist.chronicle')->middleware('permission:SEO Checklist');
    Route::post('checklist/chronicle/read', 'SeoChecklistController@markChronicleNotesRead')->name('pages.seo-checklist.chronicle.read')->middleware('permission:SEO Checklist');
    Route::post('checklist/chronicle/unread', 'SeoChecklistController@markChronicleNotesUnread')->name('pages.seo-checklist.chronicle.unread')->middleware('permission:SEO Checklist');
    Route::post('checklist/chronicle/unread-prefs', 'SeoChecklistController@updateChronicleUnreadPrefs')->name('pages.seo-checklist.chronicle.unread-prefs')->middleware('permission:SEO Checklist');
    Route::post('checklist/module-title', 'SeoChecklistController@updateModuleTitle')->name('pages.seo-checklist.module-title')->middleware('permission:SEO Checklist');
    Route::get('checklist/time', 'SeoChecklistController@timesheet')->name('pages.seo-checklist.timesheet')->middleware('permission:SEO Checklist');
    Route::get('checklist/time/export', 'SeoChecklistController@timesheetExport')->name('pages.seo-checklist.timesheet.export')->middleware('permission:SEO Checklist');
    Route::get('checklist/team', 'SeoChecklistController@team')->name('pages.seo-checklist.team')->middleware('permission:SEO Checklist');
    // CRUD команд доступен из профиля без permission SEO Checklist (общая сущность кабинета)
    Route::post('checklist/teams', 'SeoChecklistController@storeTeam')->name('pages.seo-checklist.teams.store');
    Route::post('checklist/teams/{teamId}', 'SeoChecklistController@updateTeamMeta')->name('pages.seo-checklist.teams.update')->where('teamId', '[0-9]+');
    Route::post('checklist/teams/{teamId}/delete', 'SeoChecklistController@destroyTeam')->name('pages.seo-checklist.teams.delete')->where('teamId', '[0-9]+');
    Route::post('checklist/teams/{teamId}/members', 'SeoChecklistController@storeTeamMember')->name('pages.seo-checklist.teams.members.store')->where('teamId', '[0-9]+');
    Route::post('checklist/teams/{teamId}/members/{memberId}', 'SeoChecklistController@updateTeamMember')->name('pages.seo-checklist.teams.members.update')->where(['teamId' => '[0-9]+', 'memberId' => '[0-9]+']);
    Route::post('checklist/teams/{teamId}/members/{memberId}/delete', 'SeoChecklistController@destroyTeamMember')->name('pages.seo-checklist.teams.members.delete')->where(['teamId' => '[0-9]+', 'memberId' => '[0-9]+']);
    Route::post('checklist/{id}/assign-team', 'SeoChecklistController@assignProjectTeam')->name('pages.seo-checklist.assign-team')->where('id', '[0-9]+');
    Route::get('checklist/templates', 'SeoChecklistController@templates')->name('pages.seo-checklist.templates')->middleware('permission:SEO Checklist');
    Route::post('checklist/timer/stop', 'SeoChecklistController@stopActiveTimer')->name('pages.seo-checklist.timer.stop-active')->middleware('permission:SEO Checklist');
    Route::post('checklist/templates', 'SeoChecklistController@storeTemplate')->name('pages.seo-checklist.templates.store')->middleware('permission:SEO Checklist');
    Route::post('checklist/templates/{templateId}/duplicate', 'SeoChecklistController@duplicateTemplate')->name('pages.seo-checklist.templates.duplicate')->middleware('permission:SEO Checklist')->where('templateId', '[0-9]+');
    Route::get('checklist/templates/{templateId}', 'SeoChecklistController@editTemplate')->name('pages.seo-checklist.templates.edit')->middleware('permission:SEO Checklist')->where('templateId', '[0-9]+');
    Route::post('checklist/templates/{templateId}', 'SeoChecklistController@updateTemplate')->name('pages.seo-checklist.templates.update')->middleware('permission:SEO Checklist')->where('templateId', '[0-9]+');
    Route::post('checklist/templates/{templateId}/delete', 'SeoChecklistController@destroyTemplate')->name('pages.seo-checklist.templates.delete')->middleware('permission:SEO Checklist')->where('templateId', '[0-9]+');
    Route::post('checklist/templates/{templateId}/stages', 'SeoChecklistController@storeTemplateStage')->name('pages.seo-checklist.templates.stage.store')->middleware('permission:SEO Checklist')->where('templateId', '[0-9]+');
    Route::post('checklist/templates/{templateId}/stages/skeleton', 'SeoChecklistController@applyTemplateSkeleton')->name('pages.seo-checklist.templates.stage.skeleton')->middleware('permission:SEO Checklist')->where('templateId', '[0-9]+');
    Route::post('checklist/templates/{templateId}/stages/{stageKey}', 'SeoChecklistController@updateTemplateStage')->name('pages.seo-checklist.templates.stage.update')->middleware('permission:SEO Checklist')->where(['templateId' => '[0-9]+', 'stageKey' => '[A-Za-z0-9_\\-]+']);
    Route::post('checklist/templates/{templateId}/stages/{stageKey}/move', 'SeoChecklistController@moveTemplateStage')->name('pages.seo-checklist.templates.stage.move')->middleware('permission:SEO Checklist')->where(['templateId' => '[0-9]+', 'stageKey' => '[A-Za-z0-9_\\-]+']);
    Route::post('checklist/templates/{templateId}/stages/{stageKey}/delete', 'SeoChecklistController@destroyTemplateStage')->name('pages.seo-checklist.templates.stage.delete')->middleware('permission:SEO Checklist')->where(['templateId' => '[0-9]+', 'stageKey' => '[A-Za-z0-9_\\-]+']);
    Route::post('checklist/templates/{templateId}/tasks', 'SeoChecklistController@storeTemplateTask')->name('pages.seo-checklist.templates.task.store')->middleware('permission:SEO Checklist')->where('templateId', '[0-9]+');
    Route::post('checklist/templates/{templateId}/tasks/{taskId}', 'SeoChecklistController@updateTemplateTask')->name('pages.seo-checklist.templates.task.update')->middleware('permission:SEO Checklist')->where(['templateId' => '[0-9]+', 'taskId' => '[0-9]+']);
    Route::post('checklist/templates/{templateId}/tasks/{taskId}/move', 'SeoChecklistController@moveTemplateTask')->name('pages.seo-checklist.templates.task.move')->middleware('permission:SEO Checklist')->where(['templateId' => '[0-9]+', 'taskId' => '[0-9]+']);
    Route::post('checklist/templates/{templateId}/tasks/{taskId}/subtasks', 'SeoChecklistController@storeTemplateSubtask')->name('pages.seo-checklist.templates.task.subtasks')->middleware('permission:SEO Checklist')->where(['templateId' => '[0-9]+', 'taskId' => '[0-9]+']);
    Route::post('checklist/templates/{templateId}/tasks/{taskId}/delete', 'SeoChecklistController@destroyTemplateTask')->name('pages.seo-checklist.templates.task.delete')->middleware('permission:SEO Checklist')->where(['templateId' => '[0-9]+', 'taskId' => '[0-9]+']);
    Route::get('checklist/{id}', 'SeoChecklistController@show')->name('pages.seo-checklist.show')->middleware('permission:SEO Checklist')->where('id', '[0-9]+');
    Route::get('checklist/{id}/repeats', 'SeoChecklistController@repeats')->name('pages.seo-checklist.repeats')->middleware('permission:SEO Checklist')->where('id', '[0-9]+');
    Route::post('checklist/{id}/repeats/{itemId}', 'SeoChecklistController@updateRepeat')->name('pages.seo-checklist.repeats.update')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'itemId' => '[0-9]+']);
    Route::get('checklist/{id}/pdf', 'SeoChecklistController@pdf')->name('pages.seo-checklist.pdf')->middleware('permission:SEO Checklist')->where('id', '[0-9]+');
    Route::post('checklist/{id}/team', 'SeoChecklistController@updateTeam')->name('pages.seo-checklist.team.update')->middleware('permission:SEO Checklist')->where('id', '[0-9]+');
    Route::post('checklist/{id}/title', 'SeoChecklistController@updateTitle')->name('pages.seo-checklist.title')->middleware('permission:SEO Checklist')->where('id', '[0-9]+');
    Route::post('checklist/{id}/archive', 'SeoChecklistController@archive')->name('pages.seo-checklist.archive')->middleware('permission:SEO Checklist')->where('id', '[0-9]+');
    Route::post('checklist/{id}/restore', 'SeoChecklistController@restore')->name('pages.seo-checklist.restore')->middleware('permission:SEO Checklist')->where('id', '[0-9]+');
    Route::post('checklist/{id}/delete', 'SeoChecklistController@destroy')->name('pages.seo-checklist.delete')->middleware('permission:SEO Checklist')->where('id', '[0-9]+');
    Route::post('checklist/{id}/items', 'SeoChecklistController@storeItem')->name('pages.seo-checklist.items.store')->middleware('permission:SEO Checklist')->where('id', '[0-9]+');
    Route::post('checklist/{id}/items/{itemId}', 'SeoChecklistController@updateItem')->name('pages.seo-checklist.item.update')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'itemId' => '[0-9]+']);
    Route::post('checklist/{id}/items/{itemId}/delete', 'SeoChecklistController@destroyItem')->name('pages.seo-checklist.item.delete')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'itemId' => '[0-9]+']);
    Route::post('checklist/{id}/items/{itemId}/status', 'SeoChecklistController@updateItemStatus')->name('pages.seo-checklist.item.status')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'itemId' => '[0-9]+']);
    Route::get('checklist/{id}/attachments/{attachmentId}', 'SeoChecklistController@downloadAttachment')->name('pages.seo-checklist.attachment')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'attachmentId' => '[0-9]+']);
    Route::get('checklist/{id}/notes/{noteId}/attachments.zip', 'SeoChecklistController@downloadNoteAttachmentsZip')->name('pages.seo-checklist.note.attachments.zip')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'noteId' => '[0-9]+']);
    Route::post('checklist/{id}/items/{itemId}/notes', 'SeoChecklistController@addNote')->name('pages.seo-checklist.item.notes')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'itemId' => '[0-9]+']);
    Route::post('checklist/{id}/notes/{noteId}', 'SeoChecklistController@updateNote')->name('pages.seo-checklist.note.update')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'noteId' => '[0-9]+']);
    Route::post('checklist/{id}/notes/{noteId}/delete', 'SeoChecklistController@deleteNote')->name('pages.seo-checklist.note.delete')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'noteId' => '[0-9]+']);
    Route::post('checklist/{id}/items/{itemId}/timer/start', 'SeoChecklistController@startItemTimer')->name('pages.seo-checklist.item.timer.start')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'itemId' => '[0-9]+']);
    Route::post('checklist/{id}/items/{itemId}/timer/stop', 'SeoChecklistController@stopItemTimer')->name('pages.seo-checklist.item.timer.stop')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'itemId' => '[0-9]+']);
    Route::get('checklist/{id}/items/{itemId}/time', 'SeoChecklistController@itemTimeBreakdown')->name('pages.seo-checklist.item.time')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'itemId' => '[0-9]+']);
    Route::post('checklist/{id}/items/{itemId}/subtasks', 'SeoChecklistController@addSubtask')->name('pages.seo-checklist.item.subtasks')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'itemId' => '[0-9]+']);
    Route::post('checklist/{id}/items/{itemId}/subtasks/reorder', 'SeoChecklistController@reorderSubtasks')->name('pages.seo-checklist.item.subtasks.reorder')->middleware('permission:SEO Checklist')->where(['id' => '[0-9]+', 'itemId' => '[0-9]+']);

    Route::get('search-suggestions', 'SearchSuggestionsController@index')->name('pages.search-suggestions')->middleware('permission:Search suggestions');
    Route::post('search-suggestions/collect', 'SearchSuggestionsController@collect')->name('pages.search-suggestions.collect')->middleware('permission:Search suggestions');
    Route::post('search-suggestions/export', 'SearchSuggestionsController@exportCsv')->name('pages.search-suggestions.export')->middleware('permission:Search suggestions');
    Route::get('search-suggestions/history/{id}', 'SearchSuggestionsController@historyShow')->name('pages.search-suggestions.history.show')->middleware('permission:Search suggestions');
    Route::delete('search-suggestions/history/{id}', 'SearchSuggestionsController@historyDestroy')->name('pages.search-suggestions.history.destroy')->middleware('permission:Search suggestions');
    Route::get('wordstat-keywords', 'WordstatKeywordsController@index')->name('pages.wordstat-keywords')->middleware('permission:Wordstat keywords');
    Route::post('wordstat-keywords', 'WordstatKeywordsController@store')->name('pages.wordstat-keywords.store')->middleware('permission:Wordstat keywords');
    Route::post('wordstat-keywords/presets', 'WordstatKeywordsController@storePreset')->name('pages.wordstat-keywords.presets.store')->middleware('permission:Wordstat keywords');
    Route::post('wordstat-keywords/presets/{presetId}/delete', 'WordstatKeywordsController@destroyPreset')->name('pages.wordstat-keywords.presets.destroy')->middleware('permission:Wordstat keywords')->where('presetId', '[0-9]+');
    Route::get('wordstat-keywords/{id}', 'WordstatKeywordsController@show')->name('pages.wordstat-keywords.show')->middleware('permission:Wordstat keywords')->where('id', '[0-9]+');
    Route::post('wordstat-keywords/{id}/delete', 'WordstatKeywordsController@destroy')->name('pages.wordstat-keywords.destroy')->middleware('permission:Wordstat keywords')->where('id', '[0-9]+');
    Route::post('wordstat-keywords/{id}/preview', 'WordstatKeywordsController@preview')->name('pages.wordstat-keywords.preview')->middleware('permission:Wordstat keywords')->where('id', '[0-9]+');
    Route::post('wordstat-keywords/{id}/runs', 'WordstatKeywordsController@startRun')->name('pages.wordstat-keywords.runs.store')->middleware('permission:Wordstat keywords')->where('id', '[0-9]+');
    Route::get('wordstat-keywords/{id}/runs/{runId}', 'WordstatKeywordsController@runStatus')->name('pages.wordstat-keywords.runs.show')->middleware('permission:Wordstat keywords')->where(['id' => '[0-9]+', 'runId' => '[0-9]+']);
    Route::post('wordstat-keywords/{id}/runs/{runId}/cancel', 'WordstatKeywordsController@cancelRun')->name('pages.wordstat-keywords.runs.cancel')->middleware('permission:Wordstat keywords')->where(['id' => '[0-9]+', 'runId' => '[0-9]+']);
    Route::get('wordstat-keywords/{id}/phrases', 'WordstatKeywordsController@phrases')->name('pages.wordstat-keywords.phrases')->middleware('permission:Wordstat keywords')->where('id', '[0-9]+');
    Route::get('wordstat-keywords/{id}/phrases/copy', 'WordstatKeywordsController@copyPhrases')->name('pages.wordstat-keywords.phrases.copy')->middleware('permission:Wordstat keywords')->where('id', '[0-9]+');
    Route::post('wordstat-keywords/{id}/phrases/bulk', 'WordstatKeywordsController@bulkPhrases')->name('pages.wordstat-keywords.phrases.bulk')->middleware('permission:Wordstat keywords')->where('id', '[0-9]+');
    Route::get('wordstat-keywords/{id}/groups', 'WordstatKeywordsController@groups')->name('pages.wordstat-keywords.groups')->middleware('permission:Wordstat keywords')->where(['id' => '[0-9]+']);
    Route::post('wordstat-keywords/{id}/groups', 'WordstatKeywordsController@storeGroup')->name('pages.wordstat-keywords.groups.store')->middleware('permission:Wordstat keywords')->where(['id' => '[0-9]+']);
    Route::post('wordstat-keywords/{id}/groups/{groupId}', 'WordstatKeywordsController@updateGroup')->name('pages.wordstat-keywords.groups.update')->middleware('permission:Wordstat keywords')->where(['id' => '[0-9]+', 'groupId' => '[0-9]+']);
    Route::post('wordstat-keywords/{id}/groups/{groupId}/merge', 'WordstatKeywordsController@mergeGroup')->name('pages.wordstat-keywords.groups.merge')->middleware('permission:Wordstat keywords')->where(['id' => '[0-9]+', 'groupId' => '[0-9]+']);
    Route::post('wordstat-keywords/{id}/groups/{groupId}/delete', 'WordstatKeywordsController@destroyGroup')->name('pages.wordstat-keywords.groups.destroy')->middleware('permission:Wordstat keywords')->where(['id' => '[0-9]+', 'groupId' => '[0-9]+']);
    Route::post('wordstat-keywords/{id}/clear', 'WordstatKeywordsController@clear')->name('pages.wordstat-keywords.clear')->middleware('permission:Wordstat keywords')->where('id', '[0-9]+');
    Route::get('wordstat-keywords/{id}/export', 'WordstatKeywordsController@export')->name('pages.wordstat-keywords.export')->middleware('permission:Wordstat keywords')->where('id', '[0-9]+');

    Route::get('domain-records', 'DomainRecordsController@index')->name('pages.domain-records')->middleware('permission:Domain records');
    Route::post('domain-records/lookup', 'DomainRecordsController@lookup')->name('pages.domain-records.lookup')->middleware('permission:Domain records');
    Route::post('domain-records/ip-neighbors', 'DomainRecordsController@ipNeighbors')->name('pages.domain-records.ip-neighbors')->middleware('permission:Domain records');
    Route::get('domain-records/history/{id}', 'DomainRecordsController@historyShow')->name('pages.domain-records.history.show')->middleware('permission:Domain records');
    Route::delete('domain-records/history/{id}', 'DomainRecordsController@historyDestroy')->name('pages.domain-records.history.destroy')->middleware('permission:Domain records');
    Route::post('domain-records/compare', 'DomainRecordsController@compare')->name('pages.domain-records.compare')->middleware('permission:Domain records');
    Route::post('domain-records/add-site-monitoring', 'DomainRecordsController@addSiteMonitoring')->name('pages.domain-records.add-site-monitoring')->middleware('permission:Domain records');
    Route::post('domain-records/add-domain-information', 'DomainRecordsController@addDomainInformation')->name('pages.domain-records.add-domain-information')->middleware('permission:Domain records');

    Route::get('site-types', 'SiteTypesController@index')->name('pages.site-types')->middleware('permission:Site types');
    Route::post('site-types/analyze', 'SiteTypesController@analyze')->name('pages.site-types.analyze')->middleware('permission:Site types');
    Route::post('site-types/export', 'SiteTypesController@exportCsv')->name('pages.site-types.export')->middleware('permission:Site types');
    Route::post('site-types/catalog-presets', 'SiteTypesController@storeCatalogPreset')->name('pages.site-types.catalog-presets.store')->middleware('permission:Site types');
    Route::put('site-types/catalog-presets/{id}', 'SiteTypesController@updateCatalogPreset')->name('pages.site-types.catalog-presets.update')->middleware('permission:Site types');
    Route::delete('site-types/catalog-presets/{id}', 'SiteTypesController@destroyCatalogPreset')->name('pages.site-types.catalog-presets.destroy')->middleware('permission:Site types');
    Route::get('site-types/history/{id}', 'SiteTypesController@historyShow')->name('pages.site-types.history.show')->middleware('permission:Site types');
    Route::delete('site-types/history/{id}', 'SiteTypesController@historyDestroy')->name('pages.site-types.history.destroy')->middleware('permission:Site types');

    Route::get('phrase-commerce', 'PhraseCommerceController@index')->name('pages.phrase-commerce')->middleware('permission:Phrase commerce');
    Route::post('phrase-commerce/analyze', 'PhraseCommerceController@analyze')->name('pages.phrase-commerce.analyze')->middleware('permission:Phrase commerce');
    Route::post('phrase-commerce/runs', 'PhraseCommerceController@runStore')->name('pages.phrase-commerce.runs.store')->middleware('permission:Phrase commerce');
    Route::get('phrase-commerce/runs/{id}', 'PhraseCommerceController@runShow')->name('pages.phrase-commerce.runs.show')->middleware('permission:Phrase commerce');
    Route::post('phrase-commerce/export', 'PhraseCommerceController@exportCsv')->name('pages.phrase-commerce.export')->middleware('permission:Phrase commerce');
    Route::post('phrase-commerce/history', 'PhraseCommerceController@historyStore')->name('pages.phrase-commerce.history.store')->middleware('permission:Phrase commerce');
    Route::get('phrase-commerce/history/{id}', 'PhraseCommerceController@historyShow')->name('pages.phrase-commerce.history.show')->middleware('permission:Phrase commerce');
    Route::delete('phrase-commerce/history/{id}', 'PhraseCommerceController@historyDestroy')->name('pages.phrase-commerce.history.destroy')->middleware('permission:Phrase commerce');

    Route::get('text-uniqueness', 'TextUniquenessController@index')->name('pages.text-uniqueness')->middleware('permission:Text uniqueness');
    Route::post('text-uniqueness/analyze', 'TextUniquenessController@analyze')->name('pages.text-uniqueness.analyze')->middleware('permission:Text uniqueness');
    Route::post('text-uniqueness/estimate', 'TextUniquenessController@estimate')->name('pages.text-uniqueness.estimate')->middleware('permission:Text uniqueness');
    Route::get('text-uniqueness/history/{id}', 'TextUniquenessController@historyShow')->name('pages.text-uniqueness.history.show')->middleware('permission:Text uniqueness');
    Route::delete('text-uniqueness/history/{id}', 'TextUniquenessController@historyDestroy')->name('pages.text-uniqueness.history.destroy')->middleware('permission:Text uniqueness');

    Route::match(['get', 'post'], 'esenin-text-check/settings', 'EseninTextCheckAdminController@settings')->name('pages.esenin-text-check.settings')->middleware(['role:Super Admin|admin']);
    Route::match(['get', 'post'], 'esenin-text-check', 'EseninTextCheckController@index')->name('pages.esenin-text-check')->middleware('permission:Esenin text check');
    Route::post('esenin-text-check/save', 'EseninTextCheckController@save')->name('pages.esenin-text-check.save')->middleware('permission:Esenin text check');
    Route::get('esenin-text-check/sessions', 'EseninTextCheckController@listSessions')->name('pages.esenin-text-check.sessions')->middleware('permission:Esenin text check');
    Route::get('esenin-text-check/sessions/{session}', 'EseninTextCheckController@showSession')->name('pages.esenin-text-check.session')->middleware('permission:Esenin text check');
    Route::delete('esenin-text-check/sessions/{session}', 'EseninTextCheckController@destroySession')->name('pages.esenin-text-check.session.destroy')->middleware('permission:Esenin text check');
    Route::get('esenin-text-check/sessions/{session}/versions/{version}', 'EseninTextCheckController@loadVersion')->name('pages.esenin-text-check.version')->middleware('permission:Esenin text check');
    Route::get('esenin-text-check/history/{id}', 'EseninTextCheckController@historyShow')->name('pages.esenin-text-check.history.show')->middleware('permission:Esenin text check');
    Route::delete('esenin-text-check/history/{id}', 'EseninTextCheckController@historyDestroy')->name('pages.esenin-text-check.history.destroy')->middleware('permission:Esenin text check');
    Route::post('esenin-text-check/public-share', 'EseninTextCheckController@createPublicShare')->name('pages.esenin-text-check.public.share.create')->middleware('permission:Esenin text check');
    Route::post('esenin-text-check/public-share/revoke', 'EseninTextCheckController@revokePublicShare')->name('pages.esenin-text-check.public.share.revoke')->middleware('permission:Esenin text check');

    Route::get('/generate-password', function () {
        return redirect()->route('pages.password');
    });
    Route::post('/generate-password', 'PasswordGeneratorController@createPassword')->name('generate.password');
    Route::get('/password-generator', 'PasswordGeneratorController@index')->name('pages.password');
    Route::post('/save-generated-password', 'PasswordGeneratorController@saveGenerated')->name('save.generated.password');
    Route::post('/edit-password-comment', 'PasswordGeneratorController@editComment')->name('edit.password.comment');
    Route::post('/remove-password', 'PasswordGeneratorController@remove')->name('remove.password');

    Route::post('counting-text-length', 'TextLengthController@countingTextLength')->name('counting.text.length');
    Route::get('counting-text-length', 'TextLengthController@index')->name('pages.length');

    Route::get('list-comparison', 'ListComparisonController@index')->name('list.comparison');
    Route::post('list-comparison', 'ListComparisonController@listComparison')->name('counting.list.comparison');
    Route::post('download-comparison-file', 'ListComparisonController@downloadComparisonFile')->name('download.comparison.file');

    // unique
    Route::get('unique', 'UniqueController@index');
    Route::post('unique', 'UniqueController@dataTableView')->name('unique.dataTableView');

    Route::get('unique-words', function () {
        return redirect('/unique', 301);
    });
    Route::post('unique-words', 'UniqueController@dataTableView');
    Route::post('download-unique-words', function () {
        return redirect('/unique', 301);
    });
    Route::post('download-unique-phrases', function () {
        return redirect('/unique', 301);
    });
    Route::post('download-file', function () {
        return redirect('/unique', 301);
    });

    Route::get('html-editor', 'TextEditorController@index')->name('HTML.editor');
    Route::get('create-project', 'TextEditorController@createView')->name('create.project');
    Route::get('edit-project/{id}', 'TextEditorController@editProjectView')->name('edit.project');
    Route::post('edit-project', 'TextEditorController@editProject')->name('save.edit.project');
    Route::post('save-project', 'TextEditorController@storeProject')->name('store.project');
    Route::delete('project/delete/{id}', 'TextEditorController@destroyProject')->name('delete.project');

    Route::get('edit-description/{id}', 'TextEditorController@editDescriptionView')->name('edit.description');
    Route::post('edit-description', 'TextEditorController@editDescription')->name('save.edit.description');
    Route::delete('description/delete/{id}', 'TextEditorController@destroyDescription')->name('delete.description');
    Route::get('create-description', 'TextEditorController@createDescriptionView')->name('create.description');
    Route::post('save-description', 'TextEditorController@createDescription')->name('save.description');
    Route::post('html-editor/presets', 'TextEditorController@storePreset')->name('html-editor.presets.store');
    Route::delete('html-editor/presets/{id}', 'TextEditorController@destroyPreset')->name('html-editor.presets.destroy');
    Route::post('html-editor/public-share', 'TextEditorController@createPublicShare')->name('html.editor.public.share.create');
    Route::post('html-editor/public-share/revoke', 'TextEditorController@revokePublicShare')->name('html.editor.public.share.revoke');

    Route::get('backlink', 'BacklinkController@index')->name('backlink');
    Route::post('backlink/test-telegram-alerts', 'TelegramProxyAdminController@testBacklink')
        ->name('backlink.test-telegram-alerts');
    Route::get('add-backlink', 'BacklinkController@createView')->name('add.backlink.view');
    Route::post('add-backlink', 'BacklinkController@store')->name('add.backlink');
    Route::delete('delete-backlink/{id}', 'BacklinkController@remove')->name('delete.backlink');
    Route::get('show-backlink/{id}', 'BacklinkController@show')->name('show.backlink');
    Route::post('edit-backlink', 'BacklinkController@edit')->name('save.changes.backlink');
    Route::get('check-link/{id}', 'BacklinkController@checkLink')->name('check.link');
    Route::post('check-project-links/{id}', 'BacklinkController@checkProject')->name('check.project.links');
    Route::get('check-project-links/{id}/status', 'BacklinkController@checkProjectStatus')->name('check.project.links.status');
    Route::delete('delete-link/{id}', 'BacklinkController@removeLink')->name('delete.link');
    Route::post('delete-links/{id}', 'BacklinkController@removeLinks')->name('delete.links');
    Route::post('edit-link', 'BacklinkController@editLink')->name('edit.link');
    Route::get('add-link/{id}', 'BacklinkController@addLinkView')->name('add.link.view');
    Route::post('edit-backlink', 'BacklinkController@editBacklink')->name('edit.backlink');
    Route::get('backlink-config', 'BacklinkController@config')->name('backlink.config');
    Route::post('backlink-config', 'BacklinkController@editConfig')->name('backlink.edit.config');
    Route::post('add-link', 'BacklinkController@storeLink');

    Route::get('site-monitoring', 'MonitoringDomainController@index')->name('site.monitoring');
    Route::get('add-site-monitoring', 'MonitoringDomainController@createView')->name('add.site.monitoring.view');
    Route::post('add-site-monitoring', 'MonitoringDomainController@store')->name('add.site.monitoring');
    Route::get('delete-site-monitoring/{id}', 'MonitoringDomainController@remove')->name('delete.site.monitoring');
    Route::post('check-site-monitoring', 'MonitoringDomainController@checkLink')->name('check.domain');
    Route::post('site-monitoring-reset-stats', 'MonitoringDomainController@resetStats')->name('site.monitoring.reset.stats');
    Route::post('site-monitoring-reset-all-stats', 'MonitoringDomainController@resetAllStats')->name('site.monitoring.reset.all.stats');
    Route::get('site-monitoring-project-stats', 'MonitoringDomainController@projectStats')->name('site.monitoring.project.stats');
    Route::post('site-monitoring-export-pdf', 'MonitoringDomainController@exportPdf')->name('site.monitoring.export.pdf');
    Route::post('site-monitoring-public-share', 'MonitoringDomainController@createPublicShare')->name('site.monitoring.public.share.create');
    Route::post('site-monitoring-public-share/revoke', 'MonitoringDomainController@revokePublicShare')->name('site.monitoring.public.share.revoke');
    Route::post('edit-site-monitoring', 'MonitoringDomainController@edit')->name('edit.domain');
    Route::get('site-monitoring-config', 'MonitoringDomainController@config')->name('site.monitoring.config');
    Route::post('site-monitoring-config', 'MonitoringDomainController@editConfig')->name('site.monitoring.edit.config');
    Route::post('delete-domains-monitoring', 'MonitoringDomainController@removeDomains')->name('delete.sites.monitoring');

    Route::get('verification-token/{token}', 'TelegramBotController@verificationToken')->name('verification.token');
    Route::get('reset-notification/{token}', 'TelegramBotController@resetNotification')->name('reset.notification');

    Route::get('domain-information', 'DomainInformationController@index')->name('domain.information');
    Route::get('add-domain-information', 'DomainInformationController@createView')->name('add.domain.information.view');
    Route::get('delete-domain-information/{id}', 'DomainInformationController@remove')->name('delete.domain.information');
    Route::post('add-domain-information', 'DomainInformationController@store')->name('add.domain.information.view');
    Route::post('edit-domain-information', 'DomainInformationController@edit')->name('edit.domain.information');
    Route::post('delete-domains-information', 'DomainInformationController@removeDomains')->name('delete.domain-information');
    Route::get('check-domain-information/{id}', 'DomainInformationController@checkDomain')->name('check.domain.information');
    Route::get('domain-information-project-stats', 'DomainInformationController@projectStats')->name('domain.information.project.stats');
    Route::post('domain-information-export-pdf', 'DomainInformationController@exportPdf')->name('domain.information.export.pdf');
    Route::post('domain-information-public-share', 'DomainInformationController@createPublicShare')->name('domain.information.public.share.create');
    Route::post('domain-information-public-share/revoke', 'DomainInformationController@revokePublicShare')->name('domain.information.public.share.revoke');
    Route::get('domain-information-config', 'DomainInformationController@config')->name('domain.information.config');
    Route::post('domain-information-config', 'DomainInformationController@editConfig')->name('domain.information.edit.config');

    Route::get('text-analyzer', 'TextAnalyzerController@index')->name('text.analyzer.view');
    Route::get('/redirect-to-text-analyzer/{url}', 'TextAnalyzerController@redirectToAnalyse')->name('text.analyzer.redirect');
    Route::post('text-analyzer', 'TextAnalyzerController@analyze')->name('text.analyzer');
    Route::post('text-analyzer/batch-item', 'TextAnalyzerController@batchItem')->name('text.analyzer.batch.item');
    Route::post('text-analyzer/uniqueness-estimate', 'TextAnalyzerController@uniquenessEstimate')->name('text.analyzer.uniqueness.estimate');
    Route::get('text-analyzer/uniqueness-history/{id}', 'TextAnalyzerController@uniquenessHistoryShow')->name('text.analyzer.uniqueness.history.show');
    Route::get('text-analyzer/uniqueness-history/{id}/open', 'TextAnalyzerController@uniquenessHistoryOpen')->name('text.analyzer.uniqueness.history.open');
    Route::delete('text-analyzer/uniqueness-history/{id}', 'TextAnalyzerController@uniquenessHistoryDestroy')->name('text.analyzer.uniqueness.history.destroy');
    Route::post('text-analyzer/export/excel', 'TextAnalyzerController@exportExcel')->name('text.analyzer.export.excel');
    Route::post('text-analyzer/export/pdf', 'TextAnalyzerController@exportPdf')->name('text.analyzer.export.pdf');
    Route::post('text-analyzer/public-share', 'TextAnalyzerController@createPublicShare')->name('text.analyzer.public.share.create');
    Route::post('text-analyzer/public-share/revoke', 'TextAnalyzerController@revokePublicShare')->name('text.analyzer.public.share.revoke');

    Route::get('news', 'NewsController@index')->name('news');
    Route::get('/create-news', 'NewsController@createView')->name('create.news');
    Route::post('/save-news', 'NewsController@store')->name('save.news');
    Route::post('/remove-news', 'NewsController@remove')->name('remove.news');
    Route::post('/create-comment', 'NewsController@storeComment')->name('create.comment');
    Route::post('/remove-comment', 'NewsController@removeComment')->name('remove.comment');
    Route::post('/like-news', 'NewsController@likeNews')->name('like');
    Route::get('/edit-news/{id}', 'NewsController@editNewsView')->name('edit.news');
    Route::post('/save-edit-news', 'NewsController@editNews')->name('save.edit.news');
    Route::post('/edit-comment', 'NewsController@editComment')->name('edit.comment');
    Route::post('/get-count-new-news', 'NewsController@calculateCountNewNews')->name('get.count.new.news');
    Route::post('/news/block-comment-user', 'NewsController@blockCommentUser')->name('news.block-comment-user');
    Route::post('/news/unblock-comment-user', 'NewsController@unblockCommentUser')->name('news.unblock-comment-user');

    Route::get('/competitor-analysis', 'SearchCompetitorsController@index')->name('competitor.analysis');
    Route::get('/competitor-analysis/regions', 'SearchCompetitorsController@searchRegions')->name('competitor.analysis.regions');
    Route::post('/competitor-analysis', 'SearchCompetitorsController@analyseSites')->name('analysis.sites');
    Route::post('/analyze-nesting', 'SearchCompetitorsController@analyseNesting')->name('analysis.nesting');
    Route::post('/analyze-positions', 'SearchCompetitorsController@analysePositions')->name('analysis.positions');
    Route::post('/analyze-tags', 'SearchCompetitorsController@analyseTags')->name('analysis.tags');
    Route::post('/start-competitor-progress', 'SearchCompetitorsController@startProgressBar')->name('start.competitor.progress');
    Route::post('/get-competitor-progress', 'SearchCompetitorsController@getProgressBar')->name('get.competitor.progress');
    Route::post('/remove-competitor-progress', 'SearchCompetitorsController@removeProgressBar')->name('remove.competitor.progress');
    Route::get('/competitors-config', 'SearchCompetitorsController@config')->name('competitor.config');
    Route::post('/competitors-config', 'SearchCompetitorsController@editConfig')->name('competitor.edit.config');
    Route::post('/get-recommendations', 'SearchCompetitorsController@getRecommendations')->name('competitor.get.recommendations');

    Route::post('/start-relevance-progress-percent', 'RelevanceProgressController@startProgress')->name('start.relevance.progress');
    Route::post('/get-relevance-progress-percent', 'RelevanceProgressController@getProgress')->name('get.relevance.progress');
    Route::post('/end-relevance-progress-percent', 'RelevanceProgressController@endProgress')->name('end.relevance.progress');
    Route::post('/create-link-project-with-tag', 'ProjectRelevanceHistoryTagsController@store')->name('create.link.project.with.tag');
    Route::post('/destroy-link-project-with-tag', 'ProjectRelevanceHistoryTagsController@destroy')->name('destroy.link.project.with.tag');

    Route::post('/remove-page-history', 'RelevanceController@removePageHistory')->name('remove.page.history');
    Route::get('/create-queue', 'RelevanceController@createQueue')->name('create.queue.view');
    Route::post('/create-queue', 'RelevanceController@createTaskQueue')->name('create.queue');
    Route::get('/analyze-relevance', 'RelevanceController@index')->name('relevance-analysis');
    Route::post('/analyze-relevance', 'RelevanceController@analyse')->name('analysis.relevance');
    Route::post('/repeat-analyze-main-page', 'RelevanceController@repeatMainPageAnalysis')->name('repeat.main.page.analysis');
    Route::post('/repeat-analyze-relevance', 'RelevanceController@repeatRelevanceAnalysis')->name('repeat.relevance.analysis');

    Route::get('/history', 'HistoryRelevanceController@index')->name('relevance.history');
    Route::post('/edit-group-name', 'HistoryRelevanceController@editGroupName')->name('edit.group.name');
    Route::post('/edit-history-comment', 'HistoryRelevanceController@editComment')->name('edit.history.comment');
    Route::post('/change-state', 'HistoryRelevanceController@changeCalculateState')->name('change.state');
    Route::get('/show-history/{id}', 'HistoryRelevanceController@show')->name('show.history');
    Route::get('/relevance/show-detail-html/{url}/{id}/{search}', 'HistoryRelevanceController@showDetail')->name('show.detail');
    Route::post('/get-details-history', 'HistoryRelevanceController@getDetailsInfo')->name('get.details.info');
    Route::post('/get-stories', 'HistoryRelevanceController@getStories')->name('get.stories');
    Route::post('/get-stories-v2', 'HistoryRelevanceController@getHistoryInfoV2')->name('get.stories.v2');
    Route::post('/get-stories-v2-phrase', 'HistoryRelevanceController@getPhraseStoriesV2')->name('get.stories.v2.phrase');
    Route::get('/get-file/{id}/{type}', 'HistoryRelevanceController@getFile')->name('get.relevance.file');

    Route::get('/get-history-info/{object}', 'HistoryRelevanceController@getHistoryInfo')->name('get.history.info');
    Route::post('/repeat-scan', 'HistoryRelevanceController@repeatScan')->name('repeat.scan');
    Route::post('/repeat-queue-competitors-scan', 'HistoryRelevanceController@repeatQueueCompetitorsScan')->name('repeat.queue.competitors.scan');
    Route::post('/repeat-queue-main-page-scan', 'HistoryRelevanceController@repeatQueueMainPageScan')->name('repeat.queue.main.page.scan');
    Route::post('/remove-scan-results', 'HistoryRelevanceController@removeEmptyResults')->name('remove.empty.results');
    Route::post('/remove-scan-results-with-filters', 'HistoryRelevanceController@removeEmptyResultsFilters')->name('remove.with.filters');
    Route::post('/repeat-scan-unique-sites', 'HistoryRelevanceController@repeatScanUniqueSites')->name('repeat.scan.unique.sites');
    Route::post('/check-queue-scan-state', 'HistoryRelevanceController@checkQueueScanState')->name('check.queue.scan.state');
    Route::post('/rescan-projects', 'HistoryRelevanceController@rescanProjects')->name('rescan.projects');
    Route::post('/check-state', 'HistoryRelevanceController@checkAnalyseProgress')->name('check.state');
    Route::get('/show-missing-words/{result}', 'HistoryRelevanceController@showMissingWords')->name('show.missing.words');
    Route::get('/show-child-words/{result}', 'HistoryRelevanceController@showChildrenRows')->name('show.children.rows');
    Route::get('/get-relevance-projects/', 'HistoryRelevanceController@getProjects')->name('get.relevance.projects');
    Route::get('/get-all-relevance-projects/', 'HistoryRelevanceController@getAllProjects')->name('get.all.relevance.projects');

    Route::post('/create-tag', 'RelevanceTagsController@store')->name('store.relevance.tag');
    Route::post('/destroy-tag', 'RelevanceTagsController@destroy')->name('destroy.relevance.tag');
    Route::post('/edit-tag', 'RelevanceTagsController@edit')->name('edit.relevance.tag');

    Route::get('/remove-user-jobs', 'AdminController@removeUserJobs')->name('remove.user.jobs');
    Route::get('/relevance-config', 'AdminController@showConfig')->name('show.config');
    Route::post('/change-config', 'AdminController@changeConfig')->name('changeConfig');
    Route::post('/change-cleaning-interval', 'AdminController@changeCleaningInterval')->name('change.cleaning.interval');
    Route::get('/edit-policy-files', 'AdminController@editPolicyFilesView')->name('edit.policy.files.view');
    Route::post('/edit-policy-files', 'AdminController@editPolicyFiles')->name('edit.policy.files');
    Route::post('/get-policy-document', 'AdminController@getPolicyDocument')->name('get.policy.document');
    Route::get('/balance/{response?}', 'BalanceController@index')->name('balance.index');
    Route::post('/balance/promo/preview', 'BalancePromoController@preview')->name('balance.promo.preview');
    Route::post('/balance/promo/redeem', 'BalancePromoController@redeem')->name('balance.promo.redeem');
    Route::post('/balance/companies', 'BalanceCompanyController@store')->name('balance.companies.store');
    Route::put('/balance/companies/{user_company}', 'BalanceCompanyController@update')->name('balance.companies.update');
    Route::post('/balance/invoices', 'CompanyInvoiceController@store')->name('balance.invoices.store');
    Route::post('/balance/invoices/{company_invoice}/cancel', 'CompanyInvoiceController@cancel')->name('balance.invoices.cancel');
    Route::get('/balance/invoices/{company_invoice}/pdf', 'CompanyInvoiceController@download')->name('balance.invoice.download');
    Route::get('/balance/invoices/{company_invoice}/act', 'CompanyInvoiceController@downloadAct')->name('balance.invoice.act');
    Route::post('/counting/yandex-metrics/', 'BalanceController@countingMetrics')->name('counting.metrics');
    Route::resource('balance-add', 'BalanceAddController');

    Route::get('/tariff/{confirm?}/unsubscribe', 'TariffPayController@confirmUnsubscribe')->name('tariff.unsubscribe');
    Route::post('/tariff/total', 'TariffPayController@total')->name('tariff.total');
    Route::resource('tariff', 'TariffPayController');
    Route::resource('profile/user-tariff', 'TariffSettingUserValuesController')->only([
        'create', 'show', 'store', 'destroy'
    ]);

    Route::post('/monitoring/stat/delete-queues', 'MonitoringAdminController@deleteQueues')->name('monitoring.stat.deleteQueues');
    Route::match(['get', 'post'], '/monitoring/stat', 'MonitoringAdminController@statPage')->name('monitoring.stat');
    Route::get('/monitoring/admin', 'MonitoringAdminController@adminPage')->name('monitoring.admin');
    Route::post('/monitoring/admin/settings/update', 'MonitoringSettingsController@updateOrCreate')->name('monitoring.admin.settings.update');
    Route::get('/monitoring/admin/settings/delete/{name}', 'MonitoringSettingsController@destroy')->name('monitoring.admin.settings.delete');
    Route::get('/monitoring/charts', 'MonitoringChartsController@getChartData');

    Route::get('/monitoring/project/get-search-engines', 'MonitoringProject@getSearchEngines')->name('get.search.engines');

    // Monitoring set positions
    Route::get('/monitoring/set-positions', 'MonitoringSetPositions@index')->name('set.positions');
    Route::get('/monitoring/set-positions/insert-positions', 'MonitoringSetPositions@insertPositions')->name('insert.positions');

    // Monitoring offset positions
    Route::get('/monitoring/offset-positions', 'MonitoringOffsetPositions@index')->name('offset.positions');
    Route::post('/monitoring/offset-positions', 'MonitoringOffsetPositions@offset')->name('offset.positions');

    // Monitoring keywords occurrence
    Route::get('/monitoring/{id}/occurrence/estimate', 'MonitoringOccurrenceController@estimate');
    Route::post('/monitoring/occurrence/estimate/keys', 'MonitoringOccurrenceController@estimateKeys');
    Route::post('/monitoring/occurrence', 'MonitoringOccurrenceController@update');
    Route::post('/monitoring/occurrence/keys', 'MonitoringOccurrenceController@updateKeys');

    // Monitoring export
    Route::get('/monitoring/{id}/export', 'MonitoringExportsController@download');
    Route::get('/monitoring/{id}/export/edit', 'MonitoringExportsController@edit');

    // Monitoring project creator
    Route::post('monitoring/creator/create', 'MonitoringProjectCreatorController@createProject');
    Route::post('monitoring/creator/update', 'MonitoringProjectCreatorController@updateProject');
    Route::post('monitoring/creator/edit', 'MonitoringProjectCreatorController@editProject');
    Route::post('monitoring/creator/queries', 'MonitoringProjectCreatorController@actionQueries');
    Route::get('monitoring/creator/queries', 'MonitoringProjectCreatorController@getQueries');
    Route::get('monitoring/creator/competitors', 'MonitoringProjectCreatorController@getCompetitors');
    Route::post('monitoring/creator/competitors', 'MonitoringProjectCreatorController@createCompetitors');
    Route::post('monitoring/creator/regions', 'MonitoringProjectCreatorController@actionRegion');
    Route::get('monitoring/creator/groups', 'MonitoringProjectCreatorController@getGroups');

    // Monitoring query price
    Route::get('monitoring/{id}/prices', 'MonitoringKeywordPricesController@index')->name('prices.index');
    Route::post('monitoring/{id}/prices', 'MonitoringKeywordPricesController@action')->name('prices.action');
    Route::post('monitoring/{id}/prices/budget', 'MonitoringKeywordPricesController@storeBudget')->name('prices.budget');

    // Monitoring project approve or detach projects
    Route::post('monitoring/project/approve', 'MonitoringController@approveOrDetachUser')->name('approve.project');
    Route::post('monitoring/project/attach', 'MonitoringController@attachUser')->name('approve.attach');
    Route::get('monitoring/team-invite-candidates', 'MonitoringController@teamInviteCandidates')->name('monitoring.team-invite-candidates');
    Route::post('monitoring/project/detach', 'MonitoringController@detachUser')->name('user.detach');

    // Monitoring query groups
    Route::post('monitoring/groups', 'MonitoringGroupsController@store');
    Route::get('monitoring/{id}/groups', 'MonitoringGroupsController@index')->name('groups.index');
    Route::post('monitoring/{id}/groups', 'MonitoringGroupsController@index')->name('groups.index');
    Route::post('monitoring/{id}/groups', 'MonitoringGroupsController@action')->name('groups.action');

    // Monitoring user status
    Route::post('monitoring/set-user-project-status', 'MonitoringPermissionsController@syncProjectRoles')->name('monitoring.user.project.status');
    Route::get('monitoring/get-user-status-options', 'MonitoringPermissionsController@getRoleOptions');

    // Monitoring statistics
    Route::get('/monitoring/statistics', 'MonitoringStatisticsController@index');
    Route::post('/monitoring/statistics/active-widgets', 'MonitoringStatisticsController@activeWidgets');
    Route::post('/monitoring/statistics/sort-widgets', 'MonitoringStatisticsController@sortWidgets');
    Route::get('/monitoring/statistics/manager-table', 'MonitoringStatisticsController@managerTable');
    Route::get('/monitoring/statistics/seo-table', 'MonitoringStatisticsController@seoTable');
    Route::get('/monitoring/statistics/project-table/{id}', 'MonitoringStatisticsController@projectTable');
    Route::get('/monitoring/statistics/attention-table', 'MonitoringStatisticsController@attentionTable');

    Route::get('monitoring/permissions', 'MonitoringPermissionsController@index')->name('monitoring-permissions.index');
    Route::post('monitoring/permissions', 'MonitoringPermissionsController@store')->name('monitoring-permissions.store');

    Route::get('/monitoring/{id}/copy', 'MonitoringController@copy')->name('monitoring.copy');

    Route::get('monitoring-v2', 'MonitoringV2Controller@index')->name('monitoring.v2');
    Route::get('monitoring-v2/favicon', 'MonitoringV2Controller@favicon')->name('monitoring.v2.favicon');
    Route::post('monitoring-v2/projects/list', 'MonitoringV2Controller@listProjects')->name('monitoring.v2.projects.list');
    Route::post('monitoring-v2/portfolio/top10-trend', 'MonitoringV2Controller@portfolioTop10Trend')->name('monitoring.v2.portfolio.top10-trend');
    Route::post('monitoring-v2/preferences/list-columns', 'MonitoringV2Controller@saveListColumns')->name('monitoring.v2.preferences.list-columns');
    Route::post('monitoring-v2/snapshots/fill', 'MonitoringV2Controller@fillSnapshots')->name('monitoring.v2.snapshots.fill');
    Route::post('monitoring-v2/favicons/fill', 'MonitoringV2Controller@fillFavicons')->name('monitoring.v2.favicons.fill');
    Route::get('monitoring-v2/project-stats', 'MonitoringV2Controller@projectStats')->name('monitoring.v2.project.stats');
    Route::post('monitoring-v2/public-share', 'MonitoringV2Controller@createPublicShare')->name('monitoring.public.share.create');
    Route::post('monitoring-v2/public-share/revoke', 'MonitoringV2Controller@revokePublicShare')->name('monitoring.public.share.revoke');

    Route::resource('monitoring', 'MonitoringController');

    Route::get('/monitoring/{id}/count', 'MonitoringController@getCountProject');
    Route::get('/monitoring/get-competitors-array/{project}', 'MonitoringController@getProjectCompetitors');

    Route::post('/monitoring/add-competitor', 'MonitoringController@addCompetitor')->name('monitoring.add.competitor');
    Route::post('/monitoring/add-competitors', 'MonitoringController@addCompetitors')->name('monitoring.add.competitors');
    Route::post('/monitoring/remove-competitor', 'MonitoringController@removeCompetitor')->name('monitoring.remove.competitor');
    Route::match(['get', 'post'], '/monitoring/projects/get', 'MonitoringController@getProjects')->name('monitoring.projects.get');
    Route::get('/monitoring/{project_id}/child-rows/get/{group_id?}', 'MonitoringController@getChildRowsPageByProject')->name('monitoring.child.rows.get');
    Route::post('/monitoring/competitors/history/positions/', 'MonitoringController@competitorsHistoryPositions')->name('monitoring.competitors.history.positions');
    Route::post('/monitoring/competitors/history/estimate', 'MonitoringController@estimateChangesDates')->name('monitoring.changes.dates.estimate');
    Route::post('/monitoring/competitors/check-analyse-state', 'MonitoringController@checkChangesDatesState')->name('monitoring.changes.dates.check');
    Route::post('/monitoring/competitors/check-analyse-state-batch', 'MonitoringController@checkChangesDatesStateBatch')->name('monitoring.changes.dates.check.batch');
    Route::post('/monitoring/competitors/remove-analyse', 'MonitoringController@removeChangesDatesState')->name('monitoring.changes.dates.remove');
    Route::get('/monitoring/competitors/result-analyse/{project}', 'MonitoringController@resultChangesDatesState')->name('monitoring.changes.dates.result');
    Route::get('/monitoring/top-100/{project}', 'MonitoringTopController@index')->name('monitoring.top100');
    Route::post('/monitoring/get-top/sites', 'MonitoringTopController@getTopSites')->name('monitoring.get.top.sites');

    Route::get('/monitoring/{project_id}/table', 'MonitoringKeywordsController@showDataTable')->name('monitoring.get.table.keywords');
    Route::post('/monitoring/{project_id}/table', 'MonitoringKeywordsController@showDataTable')->name('monitoring.get.table.keywords');
    Route::post('/monitoring/{project_id}/table/positions', 'MonitoringKeywordsController@showDataTablePositions')->name('monitoring.table.positions');

    Route::post('/monitoring/projects/get-positions-for-calendars', 'MonitoringController@getPositionsForCalendars')->name('monitoring.projects.get.positions.for.calendars');

    Route::post('/monitoring/get/column/settings', 'MonitoringController@getColumnSettings');
    Route::post('/monitoring/set/column/settings', 'MonitoringController@setColumnSettings');
    Route::post('/monitoring/project/set/column/settings', 'MonitoringController@setColumnSettingsForProject');
    Route::post('/monitoring/project/get/column/settings', 'MonitoringController@getColumnSettingsForProject');

    Route::post('/monitoring/parse/positions/project', 'MonitoringController@parsePositionsInProject');
    Route::post('/monitoring/parse/positions/project/keys', 'MonitoringController@parsePositionsInProjectKeys');

    Route::resource('monitoring/keywords', 'MonitoringKeywordsController');
    Route::get('/monitoring/keywords/{project_id}/create', 'MonitoringKeywordsController@create');
    Route::get('/monitoring/keywords/empty/modal', 'MonitoringKeywordsController@showEmptyModal');
    Route::get('/monitoring/keywords/show/controls/{project_id}', 'MonitoringKeywordsController@showControlsPanel')->name('keywords.show.controls.panel');
    Route::get('/monitoring/keywords/{id}/edit-plural', 'MonitoringKeywordsController@editPlural')->name('keywords.edit.plural');
    Route::post('/monitoring/keywords/update-plural', 'MonitoringKeywordsController@updatePlural')->name('keywords.update.plural');
    Route::patch('/monitoring/keywords/{project_id}/set-test-positions', 'MonitoringKeywordsController@setTestPositions')->name('keywords.set.test.positions');

    Route::post('monitoring/keywords/queue', 'MonitoringKeywordsController@addingQueue')->name('keywords.queue');

    Route::get('/monitoring/{project}/competitors', 'MonitoringController@monitoringCompetitors')->name('monitoring.competitors');
    Route::get('/monitoring-competitors/{project}', 'MonitoringController@getProjectCompetitorsInfo')->name('get.monitoring.competitors');
    Route::post('/monitoring/projects/competitors', 'MonitoringController@getCompetitorsInfo')->name('monitoring.get.competitors');
    Route::post('/monitoring/projects/competitors-domain', 'MonitoringController@getCompetitorsDomain')->name('monitoring.get.competitors.domain');
    Route::post('/monitoring/projects/competitors-page-stats', 'MonitoringController@getCompetitorsPageStats')->name('monitoring.get.competitors.page.stats');
    Route::post('/monitoring/projects/competitors-snapshot', 'MonitoringController@getCompetitorsSnapshot')->name('monitoring.get.competitors.snapshot');
    Route::get('/monitoring/{project}/competitors/positions', 'MonitoringController@competitorsPositions')->name('monitoring.competitors.positions');
    Route::get('/monitoring/{project}/competitors/dynamics', 'MonitoringController@competitorsDynamics')->name('monitoring.competitors.dynamics');
    Route::post('/monitoring/competitors/visibility', 'MonitoringController@getStatistics')->name('monitoring.get.competitors.statistics');
    Route::post('/monitoring/wait-result', 'MonitoringController@getMonitoringCompetitorsResult')->name('monitoring.wait.result');

    Route::get('/share-my-projects', 'SharingController@index')->name('sharing.view');
    Route::get('/share-my-project-config/{project}', 'SharingController@shareProjectConf')->name('share.project.conf');
    Route::get('/share-my-projects/for-email', 'SharingController@sharedProjectsForEmail')->name('sharing.projects.for.email');
    Route::post('/get-access-to-my-project', 'SharingController@setAccess')->name('get.access.to.my.project');
    Route::post('/get-multiply-access-to-my-project', 'SharingController@setMultiplyAccess')->name('get.multiply.access.to.my.project');
    Route::post('/remove-multiply-access-to-my-project', 'SharingController@removeMultiplyAccess')->name('remove.multiply.access');
    Route::post('/remove-access-to-my-project', 'SharingController@removeAccess')->name('remove.access.to.my.project');
    Route::post('/remove-guest-access', 'SharingController@removeGuestAccess')->name('remove.guest.access');
    Route::post('/change-access-to-my-project', 'SharingController@changeAccess')->name('change.access.to.my.project');
    Route::post('/create-public-share', 'SharingController@createPublicShare')->name('relevance.public.share.create');
    Route::post('/revoke-public-share', 'SharingController@revokePublicShare')->name('relevance.public.share.revoke');
    Route::get('/access-projects', 'SharingController@accessProject')->name('access.project');
    Route::get('/all-projects', 'AdminController@relevanceHistoryProjects')->name('all.relevance.projects');
    Route::get('/get-queue-count', 'AdminController@getCountQueue')->name('get.queue.count');
    Route::get('/get-user-jobs', 'AdminController@getUserJobs')->name('get.user.jobs');

    Route::get('/show-though/{though}', 'RelevanceThoughController@show')->name('show-though');
    Route::post('/start-through-analyse', 'RelevanceThoughController@startThroughAnalyse')->name('start.through.analyse');
    Route::post('/get-slice-result', 'RelevanceThoughController@getSliceResult')->name('get.slice.result');
    Route::post('/get-though-word-group', 'RelevanceThoughController@getWordGroup')->name('get.though.word.group');

    Route::post('/set-cluster-cleaning-interval', 'ClusterController@setCleaningInterval')->name('set.cluster.cleaning.interval');
    Route::get('/cluster', 'ClusterController@index')->name('cluster');
    Route::get('/cluster/regions', 'ClusterController@searchRegions')->name('cluster.regions');
    Route::redirect('/cluster-v2', '/cluster', 301);
    Route::redirect('/cluster-v2/regions', '/cluster/regions', 301);
    Route::get('/cluster-telegram-status', 'ClusterController@telegramStatus')->name('cluster.telegram.status');
    Route::post('/analysis-cluster', 'ClusterController@analyseCluster')->name('analysis.cluster');
    Route::get('/start-cluster-progress', 'ClusterController@startProgress')->name('start.cluster.progress');
    Route::get('/cluster-active-progress', 'ClusterController@activeProgress')->name('cluster.active.progress');
    Route::get('/get-cluster-progress/{id}', 'ClusterController@getProgress')->name('get.cluster.progress');
    Route::get('/get-cluster-progress/{id}/modify', 'ClusterController@getProgressModify')->name('get.cluster.progress.modify');
    Route::get('/destroy-progress/{progress}', 'ClusterController@destroyProgress')->name('destroy.progress');
    Route::get('/cluster-projects', 'ClusterController@clusterProjects')->name('cluster.projects');
    Route::post('/edit-cluster-project', 'ClusterController@edit')->name('cluster.edit');
    Route::post('/get-cluster-request/', 'ClusterController@getClusterRequest')->name('get.cluster.request');
    Route::get('/show-cluster-result/{id}', 'ClusterController@showResult')->name('show.cluster.result');
    Route::redirect('/show-cluster-result-v2/{id}', '/show-cluster-result/{id}', 301);
    Route::get('/wait-cluster-result/id', 'ClusterController@waitClusterResult')->name('wait.cluster.result');
    Route::get('/download-cluster-result/{cluster}/{type}', 'ClusterController@downloadClusterResult')->name('download.cluster.result');
    Route::get('/cluster-configuration', 'ClusterController@clusterConfiguration')->name('cluster.configuration');
    Route::post('/change-cluster-configuration', 'ClusterController@changeClusterConfiguration')->name('change.cluster.configuration');
    Route::post('/fast-scan-clusters', 'ClusterController@fastScanClusters')->name('fast.scan.clusters');
    Route::post('/set-cluster-relevance-url', 'ClusterController@setClusterRelevanceUrl')->name('set.cluster.relevance.url');
    Route::post('/set-cluster-relevance-urls', 'ClusterController@setClusterRelevanceUrls')->name('set.cluster.relevance.urls');
    Route::post('/download-cluster-sites', 'ClusterController@downloadClusterSites')->name('download.cluster.sites');
    Route::post('/download-cluster-competitors', 'ClusterController@downloadClusterCompetitors')->name('download.cluster.competitors');
    Route::post('/download-cluster-phrases', 'ClusterController@downloadClusterPhrases')->name('download.cluster.phrases');
    Route::get('/edit-clusters/{cluster}', 'ClusterController@editClusters')->name('edit.clusters');
    Route::redirect('/edit-clusters-v2/{cluster}', '/edit-clusters/{cluster}', 301);
    Route::post('/confirmation-new-cluster', 'ClusterController@confirmationNewCluster')->name('confirmation.new.cluster');
    Route::post('/edit-clusters', 'ClusterController@editCluster')->name('edit.cluster');
    Route::post('/check-group-name/', 'ClusterController@checkGroupName')->name('check.group.name');
    Route::post('/change-group-name/', 'ClusterController@changeGroupName')->name('change.group.name');
    Route::post('/reset-all-cluster-changes', 'ClusterController@resetAllChanges')->name('reset.all.cluster.changes');
    Route::post('/download-cluster-group', 'ClusterController@downloadClusterGroup')->name('download.cluster.group');
    Route::post('/save-html', 'ClusterController@saveTree')->name('save.clusters.tree');

    Route::get('/configuration-menu', 'PositionMenuItemsController@index')->name('menu.config');
    Route::redirect('/configuration-menu-v2', '/configuration-menu', 301);
    Route::redirect('/configuration-menu-classic', '/configuration-menu', 301);
    Route::post('/configuration-menu', 'PositionMenuItemsController@edit')->name('configuration.menu');
    Route::post('/restore-configuration-menu', 'PositionMenuItemsController@remove')->name('restore.configuration.menu');

    Route::get('/partners', 'PartnersController@partners')->name('partners');
    Route::get('/partners/add-group', 'PartnersController@addGroup')->name('partners.add.group');
    Route::post('/partners/add-group', 'PartnersController@saveGroup')->name('partners.save.group');
    Route::post('/partners/remove-group', 'PartnersController@removeGroup')->name('partners.remove.group');
    Route::get('/partners/edit-group/{group}', 'PartnersController@editGroupView')->name('partners.edit.group');
    Route::post('/partners/edit-group', 'PartnersController@editGroup')->name('partners.edit.save');
    Route::get('/partners/add-item', 'PartnersController@addItem')->name('partners.add.item');
    Route::post('/partners/add-item', 'PartnersController@saveItem')->name('partners.save.item');
    Route::post('/partners/remove-item', 'PartnersController@removeItem')->name('partners.remove.item');
    Route::get('/partners/edit-item/{item}', 'PartnersController@editItemView')->name('partners.edit.item');
    Route::get('/partners/admin', 'PartnersController@admin')->name('partners.admin');
    Route::post('/partners/edit-item/', 'PartnersController@editItem')->name('partners.save.edit.item');
    Route::get('/partners/r/{short_link}', 'PartnersController@redirect')->name('partners.redirect');

    Route::post('/click-tracking', 'HomeController@clickTracking')->name('click.tracking');

    // UI генерации / макросов / стоп-слов пока только админам (на доработке). История — всем.
    Route::get('/ai-generation', function () {
        return redirect(\App\User::isUserAdmin()
            ? route('ai.generation.prompt')
            : route('ai.generation.story'));
    });
    Route::get('/ai-generation/story', 'AiController@story')->name('ai.generation.story');
    Route::get('/ai-generation/all-history', 'AiController@allHistory')->name('ai.generation.all.story');
    Route::post('/ai-generation/history', 'AiController@getHistoryJson')->name('ai.generation.history.json');
    Route::get('/ai-generation/get-result/{recordId}', 'AiController@getResult')->name('ai.generation.get.result');

    Route::middleware(['ai.generation.ui.admin'])->group(function () {
        Route::get('/ai-generation/prompt', 'AiController@prompt')->name('ai.generation.prompt');
        Route::post('/ai-generation/prompt', 'AiController@generatePrompt')->name('ai.generation.prompt.generate');

        Route::get('/relevance-history/{project}', 'AiController@relevanceHistory')->name('ai.generation.relevance.history');
        Route::get('/relevance-history/getPhrases/{projectId}', 'AiController@getPhrases')->name('ai.generation.relevance.history.phrases');
        Route::get('/relevance-projects', 'AiController@getProjects')->name('ai.generation.relevance.projects');

        Route::get('/ai-generation/stopwords', 'AiGenerationStopWordController@index')->name('ai.stopwords.index');
        Route::post('/ai-generation/stopwords', 'AiGenerationStopWordController@store')->name('ai.stopwords.store');
        Route::delete('/ai-generation/stopwords/{id}', 'AiGenerationStopWordController@destroy')->name('ai.stopwords.destroy');
        Route::put('/ai-stopwords/{id}', 'AiGenerationStopWordController@update')->name('ai.stopwords.update');
        Route::get('/ai-generation/stopwords-list', 'AiGenerationStopWordController@getJson');

        Route::get('/ai-stopwords/datatable', 'AiGenerationStopWordController@datatable')->name('ai.stopwords.datatable');
        Route::get('/ai-stopwords-categories/datatable', 'AiGenerationStopWordCategoryController@datatable')->name('ai.stopwords.categories.datatable');

        Route::prefix('ai-stopwords-categories')->name('ai.stopwords.categories.')->group(function () {
            Route::post('/', 'AiGenerationStopWordCategoryController@store')->name('store');
            Route::put('/{id}', 'AiGenerationStopWordCategoryController@update')->name('update');
            Route::delete('/{id}', 'AiGenerationStopWordCategoryController@destroy')->name('destroy');
        });

        Route::prefix('ai-macros')->name('ai.macros.')->group(function () {
            Route::get('/', 'AiGenerationMacroController@index')->name('index');
            Route::get('/datatable', 'AiGenerationMacroController@datatable')->name('datatable');
            Route::post('/', 'AiGenerationMacroController@store')->name('store');
            Route::put('/{id}', 'AiGenerationMacroController@update')->name('update');
            Route::delete('/{id}', 'AiGenerationMacroController@destroy')->name('destroy');
        });
    });
});