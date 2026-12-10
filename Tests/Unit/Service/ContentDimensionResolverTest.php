<?php

declare(strict_types=1);

namespace NEOSidekick\AiAssistant\Tests\Unit\Service;

use Neos\ContentRepository\Core\Dimension\ConfigurationBasedContentDimensionSource;
use Neos\ContentRepository\Core\Dimension\ContentDimensionSourceInterface;
use Neos\ContentRepository\Core\DimensionSpace\ContentDimensionZookeeper;
use Neos\ContentRepository\Core\DimensionSpace\InterDimensionalVariationGraph;
use Neos\Neos\Domain\Model\Site;
use Neos\Neos\FrontendRouting\DimensionResolution\Resolver\NoopResolverFactory;
use NEOSidekick\AiAssistant\Exception\InvalidContentDimensionsException;
use NEOSidekick\AiAssistant\Service\ContentDimensionResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The dimensions an API caller names are checked against the content repository's configuration
 * and completed.
 *
 * The site has two dimensions. `language`: German (most general), Swiss German falling back to
 * German, French kept in sync and not allowed in Austria, English translated once. `country`:
 * Austria (most general) and Switzerland.
 */
class ContentDimensionResolverTest extends TestCase
{
    private const CONFIGURATION = [
        'language' => [
            'label' => 'Language',
            'values' => [
                'de' => [
                    'label' => 'Deutsch',
                    'options' => ['translationStrategy' => 'sync'],
                    'specializations' => [
                        'de_CH' => ['label' => 'Schweizerdeutsch'],
                    ],
                ],
                'fr' => [
                    'label' => 'Français',
                    'constraints' => ['country' => ['at' => false]],
                    'options' => ['translationStrategy' => 'sync'],
                ],
                'en' => ['label' => 'English', 'options' => ['translationStrategy' => 'once']],
                // a value the site unset with `~`
                'nl' => null,
            ],
        ],
        'country' => [
            'label' => 'Country',
            'values' => [
                'at' => ['label' => 'Österreich'],
                'ch' => ['label' => 'Schweiz'],
            ],
        ],
    ];

    #[Test]
    public function namingNoDimensionGivesTheMostGeneralDimensionSpacePoint(): void
    {
        $resolver = $this->createResolver();

        self::assertSame(['language' => 'de', 'country' => 'at'], $resolver->resolve([])->coordinates);
        self::assertSame(['language' => 'de', 'country' => 'at'], $resolver->resolve(null)->coordinates);
        self::assertSame(['language' => 'de', 'country' => 'at'], $resolver->resolve(['language' => []])->coordinates);
    }

    #[Test]
    public function theSiteDefaultFillsInWhatIsNotNamedAndIsTheSourceOfSyncValues(): void
    {
        $resolver = $this->createResolver();
        $site = $this->createSite(['language' => 'en', 'country' => 'ch']);

        self::assertSame(['language' => 'en', 'country' => 'ch'], $resolver->resolve([], 'dimensions', $site)->coordinates);
        self::assertSame(['language' => 'de', 'country' => 'ch'], $resolver->resolve(['language' => ['de']], 'dimensions', $site)->coordinates);
        self::assertSame('en', $resolver->describeConfiguration($site)['language']['defaultPreset']);
        self::assertSame('ch', $resolver->describeConfiguration($site)['country']['defaultPreset']);
        self::assertTrue($resolver->describeConfiguration($site)['language']['presets']['de']['sync'], 'Once it is not the default, German follows its own sync strategy');
        self::assertStringContainsString(
            'Make the change in language "en" instead (dimensions {"language":["en"]})',
            (string)$resolver->findSyncPresetWriteRefusal($resolver->resolve(['language' => ['fr']], 'dimensions', $site), $site)
        );
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function siteDefaultsOutsideTheVariationGraph(): array
    {
        return [
            'a forbidden combination' => [['language' => 'fr', 'country' => 'at']],
            'an unknown value' => [['language' => 'es', 'country' => 'at']],
            'an incomplete point' => [['language' => 'en']],
            'none' => [[]],
        ];
    }

    /**
     * @param array<string, string> $defaultDimensionSpacePoint
     */
    #[Test]
    #[DataProvider('siteDefaultsOutsideTheVariationGraph')]
    public function aSiteDefaultOutsideTheVariationGraphFallsBackToTheMostGeneralDimensionSpacePoint(array $defaultDimensionSpacePoint): void
    {
        $site = $this->createSite($defaultDimensionSpacePoint);

        self::assertSame(['language' => 'de', 'country' => 'at'], $this->createResolver()->resolve([], 'dimensions', $site)->coordinates);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function waysToNameSwissGerman(): array
    {
        return [
            'its fallback chain' => [['de_CH', 'de']],
            'its value in a list' => [['de_CH']],
            'its value as a string' => ['de_CH'],
            'its value with another tail' => [['de_CH', 'fr']],
        ];
    }

    #[Test]
    #[DataProvider('waysToNameSwissGerman')]
    public function aNamedValueIsUsedAndDescribedWithItsFallbackChain(mixed $value): void
    {
        $resolver = $this->createResolver();

        $dimensionSpacePoint = $resolver->resolve(['country' => ['ch'], 'language' => $value]);

        self::assertSame(['language' => 'de_CH', 'country' => 'ch'], $dimensionSpacePoint->coordinates);
        self::assertSame(
            ['language' => ['de_CH', 'de'], 'country' => ['ch']],
            $resolver->describeDimensionSpacePoint($dimensionSpacePoint)
        );
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function refusedDimensions(): array
    {
        return [
            'an unknown dimension' => [
                ['region' => ['eu']],
                '"region" is not a content dimension of this site. Configured dimensions: language, country.',
            ],
            'an unknown value' => [
                ['language' => ['es']],
                '["es"] is not a configured preset of the "language" dimension. Use the values of one of: '
                . '["de"] ("Deutsch"), ["de_CH","de"] ("Schweizerdeutsch"), ["fr"] ("Français"), ["en"] ("English").',
            ],
            'a value the site unset' => [
                ['language' => ['nl']],
                '["nl"] is not a configured preset of the "language" dimension.',
            ],
            'a list instead of an object' => [
                ['de'],
                '"dimensions" must be an object such as {"language": ["en"]}.',
            ],
            'a string instead of an object' => [
                'de',
                '"dimensions" must be an object such as {"language": ["en"]}.',
            ],
            'an object instead of a list of values' => [
                ['language' => ['first' => 'de']],
                'In "dimensions", "language" must be a list with the values of a preset, e.g. {"language": ["en"]}.',
            ],
            'a value that is not a string' => [
                ['language' => [1]],
                'In "dimensions", the values of "language" must be non-empty strings',
            ],
            'a combination the site forbids' => [
                ['language' => ['fr'], 'country' => ['at']],
                'This site does not allow language "fr" together with country "at". Choose an allowed combination.',
            ],
            'a combination that is only forbidden through a default' => [
                ['language' => ['fr']],
                'This site does not allow language "fr" together with country "at". "country" was not named, so its default preset was used. Choose an allowed combination.',
            ],
        ];
    }

    #[Test]
    #[DataProvider('refusedDimensions')]
    public function dimensionsTheSiteDoesNotHaveAreRefused(mixed $requested, string $expectedMessage): void
    {
        $this->expectException(InvalidContentDimensionsException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->createResolver()->resolve($requested);
    }

    #[Test]
    public function theMessageNamesTheArgumentThatWasChecked(): void
    {
        $this->expectExceptionMessage('"sourceDimensions" must be an object such as {"language": ["en"]}.');

        $this->createResolver()->resolve(['de'], 'sourceDimensions');
    }

    #[Test]
    public function aSiteWithoutDimensionsAcceptsOnlyRequestsThatNameNone(): void
    {
        $resolver = $this->createResolver([]);

        self::assertSame([], $resolver->resolve([])->coordinates);
        self::assertSame([], $resolver->describeDimensionSpacePoint($resolver->resolve([])));
        self::assertSame([], $resolver->describeConfiguration());

        $this->expectException(InvalidContentDimensionsException::class);
        $this->expectExceptionMessage('This site has no content dimensions, but "dimensions" names "language". Omit "dimensions".');
        $resolver->resolve(['language' => ['de']]);
    }

    #[Test]
    public function writingIntoASyncValueIsRefused(): void
    {
        $resolver = $this->createResolver();

        self::assertSame(
            'Not applied: language "fr" is a sync preset. It is re-translated automatically from language "de" each time a '
            . 'page is published there, so a change made in "fr" would be overwritten. Make the change in language "de" '
            . 'instead (dimensions {"language":["de"]}) and say that "fr" follows automatically once that page is published.',
            $resolver->findSyncPresetWriteRefusal($resolver->resolve(['language' => ['fr'], 'country' => ['ch']]))
        );
    }

    /**
     * @return array<string, array{array<string, array<int, string>>}>
     */
    public static function writableDimensions(): array
    {
        return [
            'the default value, although it says sync' => [['language' => ['de'], 'country' => ['at']]],
            'a value that is translated once' => [['language' => ['en'], 'country' => ['at']]],
            'a value without a strategy' => [['language' => ['de_CH', 'de'], 'country' => ['ch']]],
        ];
    }

    /**
     * @param array<string, array<int, string>> $dimensions
     */
    #[Test]
    #[DataProvider('writableDimensions')]
    public function writingIntoOtherValuesIsNotRefused(array $dimensions): void
    {
        $resolver = $this->createResolver();

        self::assertNull($resolver->findSyncPresetWriteRefusal($resolver->resolve($dimensions)));
    }

    #[Test]
    public function theConfigurationIsDescribedForACallerThatHasToChooseADimension(): void
    {
        self::assertSame([
            'language' => [
                'label' => 'Language',
                'defaultPreset' => 'de',
                'presets' => [
                    'de' => ['label' => 'Deutsch', 'values' => ['de'], 'sync' => false],
                    'de_CH' => ['label' => 'Schweizerdeutsch', 'values' => ['de_CH', 'de'], 'sync' => false],
                    'fr' => [
                        'label' => 'Français',
                        'values' => ['fr'],
                        'sync' => true,
                        'constraints' => ['country' => ['at' => false]],
                    ],
                    'en' => ['label' => 'English', 'values' => ['en'], 'sync' => false],
                ],
            ],
            'country' => [
                'label' => 'Country',
                'defaultPreset' => 'at',
                'presets' => [
                    'at' => ['label' => 'Österreich', 'values' => ['at'], 'sync' => false],
                    'ch' => ['label' => 'Schweiz', 'values' => ['ch'], 'sync' => false],
                ],
            ],
        ], $this->createResolver()->describeConfiguration());
    }

    #[Test]
    public function theLanguageIsTheValueOfTheConfiguredLanguageDimension(): void
    {
        $resolver = $this->createResolver([
            'lang' => [
                'label' => 'Language',
                'values' => ['de' => ['label' => 'Deutsch', 'specializations' => ['de_CH' => ['label' => 'Schweizerdeutsch']]]],
            ],
        ]);
        (new ReflectionProperty($resolver, 'languageDimensionName'))->setValue($resolver, 'lang');

        self::assertSame('de_CH', $resolver->languageOf($resolver->resolve(['lang' => 'de_CH'])));
    }

    #[Test]
    public function dimensionsWithoutTheConfiguredLanguageDimensionHaveNoLanguage(): void
    {
        $resolver = $this->createResolver();
        (new ReflectionProperty($resolver, 'languageDimensionName'))->setValue($resolver, 'lang');

        self::assertNull($resolver->languageOf($resolver->resolve(['language' => 'en', 'country' => 'at'])));
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function createResolver(array $configuration = self::CONFIGURATION): ContentDimensionResolver
    {
        $contentDimensionSource = new ConfigurationBasedContentDimensionSource($configuration);

        return new class ($contentDimensionSource) extends ContentDimensionResolver {
            public function __construct(private readonly ContentDimensionSourceInterface $contentDimensionSource)
            {
            }

            protected function getContentDimensionSource(): ContentDimensionSourceInterface
            {
                return $this->contentDimensionSource;
            }

            protected function getVariationGraph(): InterDimensionalVariationGraph
            {
                return new InterDimensionalVariationGraph(
                    $this->contentDimensionSource,
                    new ContentDimensionZookeeper($this->contentDimensionSource)
                );
            }
        };
    }

    /**
     * @param array<string, string> $defaultDimensionSpacePoint
     */
    private function createSite(array $defaultDimensionSpacePoint): Site
    {
        $site = new Site('example');
        (new ReflectionProperty(Site::class, 'sitesConfiguration'))->setValue($site, [
            '*' => [
                'contentRepository' => 'default',
                'contentDimensions' => [
                    'resolver' => ['factoryClassName' => NoopResolverFactory::class],
                    'defaultDimensionSpacePoint' => $defaultDimensionSpacePoint,
                ],
            ],
        ]);

        return $site;
    }
}
