<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * crontab.xml: `<group id>` with `<job name instance method>` and its schedule.
 */
final class CrontabXmlExtractor extends XmlConfigExtractor
{
    protected function fileName(): string
    {
        return 'crontab.xml';
    }

    protected function kind(): string
    {
        return 'crontab';
    }

    protected function version(): string
    {
        return '1';
    }

    protected function areaScoped(): bool
    {
        return false;
    }

    protected function read(\DOMElement $root, string $area): array
    {
        $facts = [];
        foreach (self::children($root, 'group') as $group) {
            foreach (self::children($group, 'job') as $job) {
                $name = self::attribute($job, 'name');
                if ('' === $name) {
                    continue;
                }
                $method = self::attribute($job, 'method');
                $instance = self::className($job->getAttribute('instance'));
                $data = ['group' => self::attribute($group, 'id')];
                foreach (['schedule', 'config_path'] as $child) {
                    $element = self::children($job, $child)[0] ?? null;
                    if (null !== $element) {
                        $data[$child] = trim((string) $element->textContent);
                    }
                }
                $facts[] = new ConfigFact('cron_job', $area, $name, '', '' === $instance ? '' : $instance . '::' . ('' === $method ? 'execute' : $method), $data, self::line($job));
            }
        }

        return $facts;
    }
}
