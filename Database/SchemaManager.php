<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class SchemaManager
{
    public const string SERVERS = 'docker_overview_servers';

    public const string ACTIONS = 'docker_overview_actions';

    /** Checked once per process: this runs on every request of the plugin. */
    private static bool $ready = false;

    public function ensureInstalled(): void
    {
        if (self::$ready) {
            return;
        }

        if (! Schema::hasTable(self::SERVERS)) {
            Schema::create(self::SERVERS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('server_id')->unique();
                $table->string('status')->default('pending')->index();
                $table->string('docker_version')->nullable();
                $table->string('compose_version')->nullable();
                // Whether Docker answered the SSH user ("user") or only with sudo ("sudo").
                $table->string('via')->nullable();
                $table->longText('containers')->nullable();
                $table->longText('images')->nullable();
                $table->text('disk')->nullable();
                // What the registries said, per image as the containers name it.
                $table->longText('updates')->nullable();
                // The compose projects "Update all projects" leaves alone.
                $table->text('manual_projects')->nullable();
                $table->text('error')->nullable();
                $table->timestamp('checked_at')->nullable();
                $table->timestamp('updates_checked_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable(self::ACTIONS)) {
            Schema::create(self::ACTIONS, function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('server_id')->index();
                $table->unsignedBigInteger('user_id')->nullable();
                // "container" or "project", and its name.
                $table->string('scope');
                $table->string('target');
                // restart, stop, start, update
                $table->string('action');
                $table->string('status')->default('running')->index();
                $table->text('log')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
                $table->index(['server_id', 'scope', 'target']);
            });
        }

        self::$ready = true;
    }

    public static function forget(): void
    {
        self::$ready = false;
    }

    public function uninstall(): void
    {
        if ((bool) config('docker-overview.drop_tables_on_uninstall', false)) {
            Schema::dropIfExists(self::SERVERS);
            Schema::dropIfExists(self::ACTIONS);
            self::$ready = false;
        }
    }
}
