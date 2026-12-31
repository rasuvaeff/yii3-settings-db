<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3SettingsDb\Exception;

/**
 * Carries the reason why a secret was left as it was out of the re-encryption
 * of one row; never leaves the provider.
 *
 * @internal
 */
final class SkippedSecret extends \RuntimeException
{
    public function __construct(
        public readonly \Throwable $reason,
    ) {
        parent::__construct($reason->getMessage(), previous: $reason);
    }
}
