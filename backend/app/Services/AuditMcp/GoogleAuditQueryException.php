<?php

namespace App\Services\AuditMcp;

use Google\ApiCore\ApiException;

/** Contains only Google Ads error enums; provider messages can contain private account data. */
class GoogleAuditQueryException extends ApiException
{
    public function __construct(int $httpStatus, string $status, public readonly array $providerErrorCodes)
    {
        parent::__construct('Google Ads rejected the report request.', $httpStatus, $status);
    }
}
