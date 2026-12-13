<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Functional\Fixtures;

use Neos\ContentRepository\Domain\Model\NodeInterface;
use Neos\Neos\Service\DataSource\AbstractDataSource;

/**
 * Offers "<prefix>-<node name>" and a fixed category, so tests can see that the data source got the
 * node and the additional data of the select box.
 */
class CategoriesTestDataSource extends AbstractDataSource
{
    /**
     * @var string
     */
    protected static $identifier = 'neosidekick-testing-categories';

    /**
     * @param array<string, mixed> $arguments
     * @return array<mixed>
     */
    public function getData(NodeInterface $node = null, array $arguments = [])
    {
        $prefix = is_string($arguments['prefix'] ?? null) ? $arguments['prefix'] : 'none';

        return [
            ['value' => 'news', 'label' => 'News', 'group' => 'Fixed'],
            ['value' => $prefix . '-' . ($node !== null ? $node->getName() : 'no-node'), 'label' => 'For this node'],
            ['value' => 'archived', 'label' => 'Archived', 'disabled' => true],
        ];
    }
}
