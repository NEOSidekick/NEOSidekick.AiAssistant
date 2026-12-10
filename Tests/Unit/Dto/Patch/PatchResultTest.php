<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\Dto\Patch;

use NEOSidekick\AiAssistant\Dto\Patch\PatchError;
use NEOSidekick\AiAssistant\Dto\Patch\PatchResult;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Nothing is rolled back on Neos 9, so a failure names what the batch already wrote: the assistant
 * must not resend the patches that landed, and must refresh the pages they changed.
 */
class PatchResultTest extends TestCase
{
    #[Test]
    public function aFailureAfterWritesNamesTheAppliedPatchesAndTheirPages(): void
    {
        $appliedResults = [
            ['index' => 0, 'operation' => 'updateNode', 'nodeId' => 'text-1'],
            ['index' => 1, 'operation' => 'deleteNode', 'nodeId' => 'text-2'],
        ];
        $error = new PatchError('boom', 2, 'updateNode', 'page-2');

        $result = PatchResult::failure(false, $error, false, $appliedResults, ['page-1', 'page-1', 'page-3'], true);

        self::assertSame(2, $result->getAppliedPatchCount());
        self::assertSame($appliedResults, $result->getResults());
        self::assertSame(['page-1', 'page-3'], $result->getDocumentNodeIds());
        self::assertSame(
            [
                'success' => false,
                'dryRun' => false,
                'error' => $error,
                'rollbackPerformed' => false,
                'appliedPatchCount' => 2,
                'results' => $appliedResults,
                'documentNodeIds' => ['page-1', 'page-3'],
                'executionStarted' => true,
            ],
            $result->jsonSerialize()
        );
    }

    #[Test]
    public function aFailureBeforeAnyWriteNamesNoAppliedPatches(): void
    {
        $error = new PatchError('refused', 1, 'moveNode', 'page-2');

        $json = PatchResult::failure(false, $error)->jsonSerialize();

        self::assertSame(0, $json['appliedPatchCount']);
        self::assertSame([], $json['results']);
        self::assertSame([], $json['documentNodeIds']);
        self::assertFalse($json['rollbackPerformed']);
        self::assertFalse($json['executionStarted']);
    }

    #[Test]
    public function aSuccessCarriesNoFailureFields(): void
    {
        $json = PatchResult::success(false, [['index' => 0, 'operation' => 'updateNode', 'nodeId' => 'text-1']], ['page-1'])->jsonSerialize();

        self::assertSame(['success', 'dryRun', 'results', 'documentNodeIds'], array_keys($json));
    }
}
