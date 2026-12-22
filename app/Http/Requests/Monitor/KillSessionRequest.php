<?php

declare(strict_types=1);

namespace App\Http\Requests\Monitor;

/**
 * The identity names the session the user saw (ServerMonitorService::kill()).
 */
class KillSessionRequest extends SessionRequest
{
    public function rules(): array
    {
        return parent::rules() + ['identity' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/']];
    }

    public function identity(): string
    {
        return $this->string('identity')->toString();
    }
}
