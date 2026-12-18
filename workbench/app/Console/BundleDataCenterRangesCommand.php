<?php

declare(strict_types=1);

namespace Workbench\App\Console;

use DateTimeImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Ranetrace\Laravel\Analytics\DataCenterRanges;

/**
 * Writes `resources/data-center-ranges.bin`, the data center range list that
 * ships with the package for the time before an application's first
 * download:
 *
 *     vendor/bin/testbench data-center-ranges:bundle list.json
 *
 * The JSON file has the shape `GET /data-center-ranges` answers with:
 * `version`, `generated_at` (ISO 8601) and the `ipv4` and `ipv6` lists. It is
 * checked and packed by `DataCenterRanges::pack()`, the code that checks and
 * packs a downloaded list, and written in the file format each machine's copy
 * has, so a list the package would refuse is refused here too and the
 * snapshot is searched in place like any copy.
 *
 * It lives in the workbench because it is for maintainers: an application that
 * installs the package never loads it.
 */
class BundleDataCenterRangesCommand extends Command
{
    protected $signature = 'data-center-ranges:bundle
                            {list : A JSON file in the shape GET /data-center-ranges answers with}
                            {--output= : Where to write the snapshot, the package\'s resources/data-center-ranges.bin by default}';

    protected $description = 'Write the data center range snapshot that ships with the package from a list in the API\'s shape';

    public function handle(): int
    {
        $source = (string) $this->argument('list');

        if (! is_file($source)) {
            $this->error("{$source} is not a file.");

            return self::FAILURE;
        }

        $payload = json_decode((string) file_get_contents($source), true);

        if (! is_array($payload)) {
            $this->error("{$source} does not hold a JSON object.");

            return self::FAILURE;
        }

        try {
            $packed = DataCenterRanges::pack($payload);
            $generatedAt = $this->generatedAt($payload['generated_at'] ?? null);
        } catch (InvalidArgumentException $e) {
            $this->error('The list was refused: '.$e->getMessage());

            return self::FAILURE;
        }

        $target = (string) ($this->option('output') ?: DataCenterRanges::bundledPath());

        if (@file_put_contents($target, DataCenterRanges::fileContents($packed['version'], $generatedAt, $packed['ipv4'], $packed['ipv6'])) === false) {
            $this->error("{$target} could not be written.");

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Wrote %s: version %s, %d IPv4 and %d IPv6 ranges after merging.',
            $target,
            $packed['version'],
            intdiv(mb_strlen($packed['ipv4'], '8bit'), DataCenterRanges::IPV4_RECORD_BYTES),
            intdiv(mb_strlen($packed['ipv6'], '8bit'), DataCenterRanges::IPV6_RECORD_BYTES),
        ));

        return self::SUCCESS;
    }

    /**
     * When the list was made, which the package reports as the snapshot's age.
     *
     * An impossible date such as month 13 is parsed with a warning and rolled
     * over into a later one, which would date the snapshot in the future and
     * make every machine prefer it over newer downloads, so a warning refuses
     * the date as an error does.
     *
     * @throws InvalidArgumentException
     */
    private function generatedAt(mixed $value): int
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $value) : false;

        if ($date === false || DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('generated_at is missing or is not a date.');
        }

        return $date->getTimestamp();
    }
}
