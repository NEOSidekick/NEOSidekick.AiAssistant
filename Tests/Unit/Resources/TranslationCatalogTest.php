<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\Resources;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The consent screen is the only page a Neos editor ever sees from this package, and the key
 * management module is where an administrator decides about the installation's key from one
 * sentence, so a translated catalogue that silently lost a unit would show a raw label there.
 * Every translated catalogue of the two must therefore carry the full set of ids the English
 * source defines.
 */
class TranslationCatalogTest extends TestCase
{
    private const TRANSLATIONS_PATH = __DIR__ . '/../../../Resources/Private/Translations';

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function translatedCatalogueProvider(): array
    {
        return [
            'Agent, german' => ['Agent', 'de'],
            'Agent, french' => ['Agent', 'fr'],
            'Key management, german' => ['BackendModule/KeyManagement', 'de'],
            'Key management, french' => ['BackendModule/KeyManagement', 'fr'],
        ];
    }

    #[Test]
    #[DataProvider('translatedCatalogueProvider')]
    public function everyTranslatedCatalogueCarriesEveryEnglishTransUnitId(string $catalogue, string $language): void
    {
        $expectedIds = $this->readTransUnitIds($catalogue, 'en');
        self::assertNotEmpty($expectedIds, sprintf('the English %s catalogue is the reference', $catalogue));

        $actualIds = $this->readTransUnitIds($catalogue, $language);

        self::assertEqualsCanonicalizing(
            $expectedIds,
            $actualIds,
            sprintf('the %s %s catalogue must carry exactly the ids of the English one', $language, $catalogue)
        );
    }

    #[Test]
    #[DataProvider('translatedCatalogueProvider')]
    public function everyTranslatedUnitHasANonEmptyTranslation(string $catalogue, string $language): void
    {
        foreach ($this->loadTransUnits($catalogue, $language) as $id => $translation) {
            self::assertNotSame('', trim($translation), sprintf('%s %s:%s is empty', $catalogue, $language, $id));
        }
    }

    /**
     * The placeholders are positional, so a dropped `{0}` would render a sentence missing the
     * client name, the editor name, the redirect target or the registered host.
     */
    #[Test]
    #[DataProvider('translatedCatalogueProvider')]
    public function everyTranslatedUnitKeepsThePlaceholdersOfItsEnglishSource(string $catalogue, string $language): void
    {
        $sources = $this->loadTransUnits($catalogue, 'en');

        foreach ($this->loadTransUnits($catalogue, $language) as $id => $translation) {
            self::assertArrayHasKey($id, $sources, sprintf('%s %s:%s has no English source', $catalogue, $language, $id));
            self::assertSame(
                $this->extractPlaceholders($sources[$id]),
                $this->extractPlaceholders($translation),
                sprintf('%s %s:%s must keep the placeholders of the English source', $catalogue, $language, $id)
            );
        }
    }

    /**
     * @return array<int, string>
     */
    private function readTransUnitIds(string $catalogue, string $language): array
    {
        return array_keys($this->loadTransUnits($catalogue, $language));
    }

    /**
     * The English catalogue is a source-only file, every translated one carries `target` elements,
     * so the rendered text is whichever of the two the file defines last.
     *
     * @return array<string, string>
     */
    private function loadTransUnits(string $catalogue, string $language): array
    {
        $path = sprintf('%s/%s/%s.xlf', self::TRANSLATIONS_PATH, $language, $catalogue);
        self::assertFileExists($path);

        $document = new DOMDocument();
        self::assertTrue($document->load($path), sprintf('%s is not well-formed XML', $path));

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('xliff', 'urn:oasis:names:tc:xliff:document:1.2');

        $units = [];
        foreach ($xpath->query('//xliff:trans-unit') as $unit) {
            $id = $unit->getAttribute('id');
            self::assertNotSame('', $id, sprintf('a trans-unit in %s has no id', $path));
            self::assertArrayNotHasKey($id, $units, sprintf('%s defines the id %s twice', $path, $id));

            $targets = $xpath->query('./xliff:target', $unit);
            $texts = $targets->length > 0 ? $targets : $xpath->query('./xliff:source', $unit);
            self::assertGreaterThan(0, $texts->length, sprintf('%s:%s has no text', $path, $id));

            $units[$id] = (string)$texts->item(0)->textContent;
        }

        return $units;
    }

    /**
     * @return array<int, string>
     */
    private function extractPlaceholders(string $text): array
    {
        preg_match_all('/\{\d+\}/', $text, $matches);
        sort($matches[0]);

        return $matches[0];
    }
}
