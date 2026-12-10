<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Service\Resync;

/**
 * Parses and validates the re-sync date range (FR-040, FR-043). Pure.
 */
class ResyncOptionsParser
{
    public const FORMAT_DATE = 'Y-m-d';
    public const FORMAT_DATETIME = 'Y-m-d H:i:s';

    /**
     * @param string $from
     * @param string $to
     * @return string[] ['from' => local Y-m-d H:i:s, 'to' => local Y-m-d H:i:s], both inclusive
     * @throws \InvalidArgumentException
     */
    public function parseRange(string $from, string $to): array
    {
        $fromValue = $this->parse(trim($from), '--from', false);
        $toValue = $this->parse(trim($to), '--to', true);

        if ($fromValue > $toValue) {
            throw new \InvalidArgumentException(
                sprintf('--from (%s) is after --to (%s)', $fromValue, $toValue)
            );
        }

        return ['from' => $fromValue, 'to' => $toValue];
    }

    /**
     * @param string $localFrom Y-m-d H:i:s in $timezone
     * @param string $localTo Y-m-d H:i:s in $timezone
     * @param string $timezone
     * @return string[] ['from' => UTC Y-m-d H:i:s, 'to' => UTC Y-m-d H:i:s]
     * @throws \InvalidArgumentException
     */
    public function toUtcRange(string $localFrom, string $localTo, string $timezone): array
    {
        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Exception $ex) {
            throw new \InvalidArgumentException(sprintf('Invalid time zone "%s"', $timezone), 0, $ex);
        }

        $utc = new \DateTimeZone('UTC');

        return [
            'from' => $this->convert($localFrom, $zone, $utc),
            'to' => $this->convert($localTo, $zone, $utc)
        ];
    }

    /**
     * @param string $value
     * @param string $option
     * @param bool $endOfDay
     * @return string
     * @throws \InvalidArgumentException
     */
    protected function parse(string $value, string $option, bool $endOfDay): string
    {
        $utc = new \DateTimeZone('UTC');

        foreach ([self::FORMAT_DATETIME, self::FORMAT_DATE] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $value, $utc);

            if (false === $date || $this->hasParseErrors() || $date->format($format) !== $value) {
                continue;
            }

            if (self::FORMAT_DATE === $format && $endOfDay) {
                $date->setTime(23, 59, 59);
            }

            return $date->format(self::FORMAT_DATETIME);
        }

        throw new \InvalidArgumentException(
            sprintf('Invalid %s "%s": expected YYYY-MM-DD or "YYYY-MM-DD HH:MM:SS"', $option, $value)
        );
    }

    /**
     * DateTime::getLastErrors() returns false on PHP >= 8.2 when there were no errors.
     *
     * @return bool
     */
    protected function hasParseErrors(): bool
    {
        $errors = \DateTime::getLastErrors();

        return is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
    }

    /**
     * @param string $local
     * @param \DateTimeZone $zone
     * @param \DateTimeZone $utc
     * @return string
     */
    protected function convert(string $local, \DateTimeZone $zone, \DateTimeZone $utc): string
    {
        $date = \DateTime::createFromFormat('!' . self::FORMAT_DATETIME, $local, $zone);

        if (false === $date) {
            throw new \InvalidArgumentException(sprintf('Invalid local date "%s"', $local));
        }

        return $date->setTimezone($utc)->format(self::FORMAT_DATETIME);
    }
}
