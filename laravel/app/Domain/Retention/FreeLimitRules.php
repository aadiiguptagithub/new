<?php

namespace App\Domain\Retention;

use App\Domain\Platform\Actions\PlatformSettings;
use Illuminate\Support\Facades\Schema;

/** What SaaS Admin decided about companies without a paid plan that keep more than the Free plan allows. Off until it is switched on. */
class FreeLimitRules
{
    /** The section of the platform settings, and the address of its page. */
    public const SECTION = 'over-limit';

    public const TABLE = 'over_limit_notices';

    public const OFF = 'off';

    /** The owner is asked to choose a plan. Nothing is ever deleted. */
    public const REMIND = 'remind';

    /** The owner is told a date. After it the oldest data above the Free limit is deleted. */
    public const DELETE = 'delete';

    public const NOT_READY = 'Run the latest database update first. This can be switched on after that.';

    public const DAYS = 14;

    public const MIN_DAYS = 7;

    public const MAX_DAYS = 90;

    public function __construct(private PlatformSettings $settings) {}

    public function mode(): string
    {
        $mode = $this->settings->read(self::SECTION)['limit_mode'] ?? self::OFF;

        return in_array($mode, [self::REMIND, self::DELETE], true) ? $mode : self::OFF;
    }

    public function on(): bool
    {
        return $this->mode() !== self::OFF;
    }

    public function deletes(): bool
    {
        return $this->mode() === self::DELETE;
    }

    /** Days between the first warning and the deletion. */
    public function days(): int
    {
        $days = $this->settings->read(self::SECTION)['limit_days'] ?? self::DAYS;

        return is_numeric($days) ? min(self::MAX_DAYS, max(self::MIN_DAYS, (int) $days)) : self::DAYS;
    }

    /** The database update of 30 December 2026 is in place. Without it the rule cannot be switched on. */
    public static function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }
}
