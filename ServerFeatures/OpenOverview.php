<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\ServerFeatures;

use App\DTOs\DynamicForm;
use App\ServerFeatures\Action;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Support\StatusForm;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Inertia\Inertia;

class OpenOverview extends Action
{
    public function name(): string
    {
        return 'Status';
    }

    public function active(): bool
    {
        return true;
    }

    public function form(): ?DynamicForm
    {
        return StatusForm::forServer($this->server);
    }

    public function handle(Request $request): void
    {
        throw new HttpResponseException(Inertia::location(Urls::inVito($this->server->id)));
    }
}
