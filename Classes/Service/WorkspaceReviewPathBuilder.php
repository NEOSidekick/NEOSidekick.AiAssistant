<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Service;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Routing\UriBuilder;

/**
 * Builds the address of the workspace review page (NEOSidekick.WorkspaceReview) for a set of pages,
 * as the apply-patches answer returns it in `reviewPath`.
 *
 * The result is path and query only, with the subdirectory of the installation if there is one:
 * the caller knows the origin of the site and prepends it.
 *
 * @Flow\Scope("singleton")
 */
class WorkspaceReviewPathBuilder
{
    private const REVIEW_MODULE = 'management/workspaces/show';

    /**
     * @param string $workspaceName The workspace to review
     * @param array<int, string> $documentContextPaths Context paths of the pages to show
     * @param UriBuilder $uriBuilder A URI builder bound to the current request; it is reset
     * @return string|null Path and query starting with one "/", or null when there is no page or no such path
     * @throws \Neos\Flow\Mvc\Routing\Exception\MissingActionNameException
     * @throws \Neos\Flow\Http\Exception
     */
    public function build(string $workspaceName, array $documentContextPaths, UriBuilder $uriBuilder): ?string
    {
        if ($documentContextPaths === []) {
            return null;
        }

        // The action is not passed as "@action" in the module arguments, as Neos' ModuleViewHelper
        // does: that gives another URL shape than the one the Neos UI opens.
        $reviewPath = $uriBuilder->reset()->uriFor(
            'index',
            [
                'module' => self::REVIEW_MODULE,
                'moduleArguments' => [
                    'workspace' => ['__identity' => $workspaceName],
                    'documents' => array_values($documentContextPaths),
                ],
            ],
            'Backend\Module',
            'Neos.Neos'
        );

        if (!str_starts_with($reviewPath, '/') || str_starts_with($reviewPath, '//')) {
            return null;
        }

        return $reviewPath;
    }
}
