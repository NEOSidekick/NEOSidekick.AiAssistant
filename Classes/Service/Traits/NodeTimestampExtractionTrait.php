<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service\Traits;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;

/**
 * Reads the timestamps the content repository stores for a node, under the Neos 8 names the
 * agent API has always used. The values are passed on as stored:
 *
 * - `creationDateTime`: when the node was originally created; publishing keeps the value, a
 *   dimension variant gets the time it was created
 * - `lastModificationDateTime`: when the node itself was originally last changed, else its creation
 * - `lastPublicationDateTime`: when the node in the live workspace was last written by a
 *   publication; null if the node is not in the live workspace, or if the node that was read has
 *   changes the live workspace does not have
 */
trait NodeTimestampExtractionTrait
{
    /**
     * @param Node|null $liveNode The node at the same dimension space point in the live workspace, null if it is not there
     * @return array{creationDateTime: string, lastModificationDateTime: string, lastPublicationDateTime: string|null}
     */
    protected function extractTimestamps(Node $node, ?Node $liveNode): array
    {
        $timestamps = $node->timestamps;
        // Neither publishing nor rebasing changes the original timestamps, so equal ones are the same state of the node.
        $isPublished = $liveNode !== null
            && $liveNode->originDimensionSpacePoint->equals($node->originDimensionSpacePoint)
            && $liveNode->timestamps->originalCreated == $timestamps->originalCreated
            && $liveNode->timestamps->originalLastModified == $timestamps->originalLastModified;

        return [
            'creationDateTime' => $this->formatTimestamp($timestamps->originalCreated),
            'lastModificationDateTime' => $this->formatTimestamp($timestamps->originalLastModified ?? $timestamps->originalCreated),
            'lastPublicationDateTime' => $isPublished
                ? $this->formatTimestamp($liveNode->timestamps->lastModified ?? $liveNode->timestamps->created)
                : null,
        ];
    }

    /**
     * The content repository stores UTC; the API answers in the server's timezone, like `generatedAt`.
     */
    private function formatTimestamp(\DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(\DateTimeInterface::ATOM);
    }
}
