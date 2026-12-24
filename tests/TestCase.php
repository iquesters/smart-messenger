<?php

namespace Iquesters\SmartMessenger\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Iquesters\SmartMessenger\SmartMessengerServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app)
    {
        return [
            SmartMessengerServiceProvider::class,
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Load package migrations
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // Test-only mirror of the already released Util 0007 audience field.
        if (Schema::hasTable('messages') && !Schema::hasColumn('messages', 'conversation_type')) {
            Schema::table('messages', function (Blueprint $table) {
                $table->string('conversation_type', 16)->default('LEGACY');
            });
        }
    }
}