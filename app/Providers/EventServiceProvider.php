<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array
     */
    protected $listen = [
        // ext: account (database/ext/80-account.sql)
        'ext.user.login' => [\App\Ext\Account\Listeners\CancelDeletionOnLogin::class],
        'eloquent.created: App\Models\TicketMessage' => [\App\Ext\TicketAttachment\Listeners\BindStagedAttachments::class],
    ];

    protected $subscribe = [
        \App\Ext\Finance\FinanceListeners::class,
        \App\Ext\Integration\CrossFeatureListeners::class,
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        parent::boot();

        // area notify: outgoing webhooks for every ext.* event
        \App\Ext\Webhook\WebhookService::register();
    }
}
