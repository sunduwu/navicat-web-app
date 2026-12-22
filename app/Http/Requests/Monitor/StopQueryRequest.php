<?php

declare(strict_types=1);

namespace App\Http\Requests\Monitor;

/**
 * The fingerprint names the query the user saw (ServerMonitorService::stopQuery()).
 */
class StopQueryRequest extends SessionRequest
{
    public function rules(): array
    {
        return parent::rules() + ['fingerprint' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/']];
    }

    public function fingerprint(): string
    {
        return $this->string('fingerprint')->toString();
    }
}
