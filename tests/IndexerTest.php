<?php

declare(strict_types=1);

namespace Atoolo\CrawlerIndexer\Tests;

use Atoolo\CrawlerIndexer\Config\PipelineConfig;
use Atoolo\CrawlerIndexer\Config\PipelineConfigHelper;
use Atoolo\CrawlerIndexer\Dto\ExtractedData;
use Atoolo\CrawlerIndexer\Pipeline\Indexer\Indexer;
use Atoolo\CrawlerIndexer\Exception\ThresholdNotMetException;
use Atoolo\Search\Dto\Indexer\IndexerStatus;
use Atoolo\Search\Service\Indexer\IndexerProgressHandler;
use Atoolo\Search\Service\Indexer\SolrIndexService;
use Atoolo\Search\Service\Indexer\SolrIndexUpdater;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Solarium\QueryType\Update\Query\Document;

final class IndexerTest extends TestCase
{
    use SolrUpdaterTypes;

    private PipelineConfig $config;

    private function makeConfig(array $overrides = []): PipelineConfig
    {
        $ctx = array_merge([
            'sp_id' => 'test-source',
            'sp_cleanup_threshold' => 0,
            'sp_introText_present' => false,
            'sp_datetime_present' => false,
        ], $overrides);
        $logger = $this->createStub(LoggerInterface::class);
        $helper = new PipelineConfigHelper($ctx, $logger);

        return new PipelineConfig($helper);
    }

    private function makeIndexer(
        array $configOverrides = [],
        ?IndexerProgressHandler $progressHandler = null,
        ?SolrIndexService $indexService = null,
        ?LoggerInterface $logger = null,
    ): Indexer {
        $updateResult = $this->createMock(self::solrUpdateResultClass());
        $updateResult->method('getStatus')->willReturn(0);

        $updater = $this->createMock(SolrIndexUpdater::class);
        $updater->method('createDocument')->willReturn(self::newSolrDocument());
        $updater->method('update')->willReturn($updateResult);

        $defaultIndexService = $this->createMock(SolrIndexService::class);
        $defaultIndexService->method('updater')->willReturn($updater);

        $defaultProgressHandler = $this->createStub(IndexerProgressHandler::class);
        $defaultProgressHandler->method('getStatus')->willReturn(IndexerStatus::empty());

        $this->config = $this->makeConfig($configOverrides);

        return new Indexer(
            $progressHandler ?? $defaultProgressHandler,
            $indexService ?? $defaultIndexService,
            $logger ?? $this->createStub(LoggerInterface::class),
        );
    }

    /**
     * Builds an Indexer whose updater records every added Solr document into
     * $added, so tests can inspect dedup and the generated id/url fields.
     *
     * @param array<int, Document> $added
     * @param array<string, mixed> $configOverrides
     */
    private function makeCapturingIndexer(array &$added, array $configOverrides = []): Indexer
    {
        $updateResult = $this->createMock(self::solrUpdateResultClass());
        $updateResult->method('getStatus')->willReturn(0);

        $updater = $this->createMock(SolrIndexUpdater::class);
        $updater->method('createDocument')->willReturnCallback(static fn(): Document => self::newSolrDocument());
        $updater->method('addDocument')->willReturnCallback(
            static function (Document $document) use (&$added): void {
                $added[] = $document;
            },
        );
        $updater->method('update')->willReturn($updateResult);

        $indexService = $this->createMock(SolrIndexService::class);
        $indexService->method('updater')->willReturn($updater);

        $progressHandler = $this->createStub(IndexerProgressHandler::class);
        $progressHandler->method('getStatus')->willReturn(IndexerStatus::empty());

        $this->config = $this->makeConfig($configOverrides);

        return new Indexer(
            $progressHandler,
            $indexService,
            $this->createStub(LoggerInterface::class),
        );
    }

    public function testDeduplicatesDocumentsWithIdenticalContent(): void
    {
        $added = [];
        $indexer = $this->makeCapturingIndexer($added);

        $indexer->doIndex([
            new ExtractedData('https://example.com/a', 'Same Title'),
            new ExtractedData('https://example.com/b', 'Same Title'), // same title/intro/date → duplicate
            new ExtractedData('https://example.com/c', 'Other Title'),
        ], $this->config);

        $this->assertCount(2, $added);
    }

    /**
     * The pipeline hands over its lazy chain, not an array.
     */
    public function testIndexesDocumentsFromAGenerator(): void
    {
        $added = [];
        $indexer = $this->makeCapturingIndexer($added);

        $documents = (static function (): \Generator {
            yield new ExtractedData('https://example.com/a', 'Same Title');
            yield new ExtractedData('https://example.com/b', 'Same Title');
            yield new ExtractedData('https://example.com/c', 'Other Title');
        })();

        $indexer->doIndex($documents, $this->config);

        $this->assertCount(2, $added);
    }

    public function testMultipleDocumentsFromSameUrlGetDistinctGeneratedIds(): void
    {
        $added = [];
        $indexer = $this->makeCapturingIndexer($added);

        $url = 'https://example.com/overview';
        $indexer->doIndex([
            new ExtractedData($url, 'Document One'),
            new ExtractedData($url, 'Document Two'),
        ], $this->config);

        $this->assertCount(2, $added);

        $ids = array_map(static fn(Document $d): mixed => $d->getFields()['id'], $added);
        // The id is no longer the URL, and same-page documents get distinct ids.
        $this->assertNotSame($url, $ids[0]);
        $this->assertNotSame($ids[0], $ids[1]);
        // The URL is still stored in its own field.
        $this->assertSame($url, $added[0]->getFields()['url']);
    }

    public function testDoIndexWithSuccessfulItemsReturnsStatus(): void
    {
        $indexer = $this->makeIndexer();

        $status = $indexer->doIndex([
            new ExtractedData('https://example.com/page1', 'Page 1'),
            new ExtractedData('https://example.com/page2', 'Page 2'),
        ], $this->config);

        $this->assertInstanceOf(IndexerStatus::class, $status);
    }

    public function testDoIndexThrowsWhenSuccessCountBelowThreshold(): void
    {
        // threshold=5 means successCount must be > 5
        $indexer = $this->makeIndexer(['sp_cleanup_threshold' => 5]);

        $this->expectException(ThresholdNotMetException::class);

        // Processing 0 items → successCount=0 ≤ threshold=5 → ThresholdNotMetException
        $indexer->doIndex([], $this->config);
    }

    public function testDoIndexSetsTitleAndSpTitle(): void
    {
        $added = [];
        $indexer = $this->makeCapturingIndexer($added);

        $indexer->doIndex([
            new ExtractedData('https://example.com/', 'Haupt- und Finanzausschuss'),
        ], $this->config);

        $this->assertCount(1, $added);
        $fields = $added[0]->getFields();
        $this->assertSame('Haupt- und Finanzausschuss', $fields['title']);
        $this->assertSame('Haupt- und Finanzausschuss', $fields['sp_title']);
    }

    public function testDoIndexMarksDocumentsAsHtml(): void
    {
        $added = [];
        $indexer = $this->makeCapturingIndexer($added);

        $indexer->doIndex([
            new ExtractedData('https://example.com/', 'Title'),
        ], $this->config);

        $this->assertCount(1, $added);
        // The Sitekit search result list reads contenttype of every external
        // document and fails without it.
        $this->assertSame('text/html', $added[0]->getFields()['contenttype']);
    }

    public function testDoIndexWithIntroTextPresentSetsIntroField(): void
    {
        $added = [];
        $indexer = $this->makeCapturingIndexer($added, ['sp_introText_present' => true]);

        $indexer->doIndex([
            new ExtractedData('https://example.com/', 'Title', 'Intro text here'),
        ], $this->config);

        $this->assertCount(1, $added);
        $this->assertSame('Intro text here', $added[0]->getFields()['sp_intro']);
        // atoolo/search-bundle and the Sitekit search read the teaser text of
        // external documents from description.
        $this->assertSame('Intro text here', $added[0]->getFields()['description']);
    }

    public function testDoIndexWithoutIntroTextPresentOmitsIntroField(): void
    {
        $added = [];
        $indexer = $this->makeCapturingIndexer($added, ['sp_introText_present' => false]);

        $indexer->doIndex([
            new ExtractedData('https://example.com/', 'Title', 'Intro text here'),
        ], $this->config);

        $this->assertCount(1, $added);
        $this->assertArrayNotHasKey('sp_intro', $added[0]->getFields());
        $this->assertArrayNotHasKey('description', $added[0]->getFields());
    }

    public function testDoIndexWithDatetimePresentSetsDateField(): void
    {
        $added = [];
        $indexer = $this->makeCapturingIndexer($added, ['sp_datetime_present' => true]);
        $date = new \DateTimeImmutable('2026-01-01T00:00:00Z');

        $indexer->doIndex([
            new ExtractedData('https://example.com/', 'Title', null, $date),
        ], $this->config);

        $this->assertCount(1, $added);
        $this->assertSame($date, $added[0]->getFields()['sp_date']);
    }

    public function testDoIndexWithoutDatetimePresentOmitsDateField(): void
    {
        $added = [];
        $indexer = $this->makeCapturingIndexer($added, ['sp_datetime_present' => false]);

        $indexer->doIndex([
            new ExtractedData('https://example.com/', 'Title', null, new \DateTimeImmutable('2026-01-01')),
        ], $this->config);

        $this->assertCount(1, $added);
        $this->assertArrayNotHasKey('sp_date', $added[0]->getFields());
    }

    public function testDoIndexWithValidDateDoesNotLogWarning(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        $indexer = $this->makeIndexer(['sp_datetime_present' => true], logger: $logger);

        $status = $indexer->doIndex([
            new ExtractedData('https://example.com/', 'Title', null, new \DateTimeImmutable('2026-01-01')),
        ], $this->config);

        $this->assertInstanceOf(IndexerStatus::class, $status);
    }

    public function testDoIndexLogsWarningWhenDateFieldCannotBeSet(): void
    {
        $document = $this->createMock(self::solrDocumentClass());
        $document->method('setField')->willReturnCallback(
            static function (string $name) use (&$document): Document {
                if ('sp_date' === $name) {
                    throw new \RuntimeException('invalid date');
                }

                return $document;
            },
        );

        $updateResult = $this->createMock(self::solrUpdateResultClass());
        $updateResult->method('getStatus')->willReturn(0);

        $updater = $this->createMock(SolrIndexUpdater::class);
        $updater->method('createDocument')->willReturn($document);
        $updater->expects($this->once())->method('addDocument')->with($document);
        $updater->method('update')->willReturn($updateResult);

        $indexService = $this->createMock(SolrIndexService::class);
        $indexService->method('updater')->willReturn($updater);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('[Indexer] Invalid date format');

        $indexer = $this->makeIndexer(['sp_datetime_present' => true], indexService: $indexService, logger: $logger);

        $indexer->doIndex([
            new ExtractedData('https://example.com/', 'Title', null, new \DateTimeImmutable('2026-01-01')),
        ], $this->config);
    }

    public function testDoIndexLogsErrorWhenSolrUpdateStatusIsNonZero(): void
    {
        $updateResult = $this->createMock(self::solrUpdateResultClass());
        $updateResult->method('getStatus')->willReturn(1);
        $updateResult->method('getResponse')->willReturn(
            new \Solarium\Core\Client\Response('', ['HTTP/1.1 500 Internal Server Error']),
        );

        $updater = $this->createMock(SolrIndexUpdater::class);
        $updater->method('createDocument')->willReturn(self::newSolrDocument());
        $updater->method('update')->willReturn($updateResult);

        $indexService = $this->createMock(SolrIndexService::class);
        $indexService->method('updater')->willReturn($updater);

        $progressHandler = $this->createMock(IndexerProgressHandler::class);
        $progressHandler->method('getStatus')->willReturn(IndexerStatus::empty());
        $progressHandler->expects($this->once())->method('error');

        $this->config = $this->makeConfig();
        $indexer = new Indexer(
            $progressHandler,
            $indexService,
            $this->createStub(LoggerInterface::class),
        );

        $indexer->doIndex([
            new ExtractedData('https://example.com/', 'Title'),
        ], $this->config);
    }

    public function testDoIndexRethrowsWhenSolrUpdateThrows(): void
    {
        $updater = $this->createMock(SolrIndexUpdater::class);
        $updater->method('createDocument')->willReturn(self::newSolrDocument());
        $updater->method('update')->willThrowException(new \RuntimeException('Solr not reachable'));

        $indexService = $this->createMock(SolrIndexService::class);
        $indexService->method('updater')->willReturn($updater);

        $this->config = $this->makeConfig();
        $indexer = new Indexer(
            $this->createStub(IndexerProgressHandler::class),
            $indexService,
            $this->createStub(LoggerInterface::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Solr not reachable');

        $indexer->doIndex([
            new ExtractedData('https://example.com/', 'Title'),
        ], $this->config);
    }

    public function testDoIndexCatchesItemExceptionAndContinues(): void
    {
        $callCount = 0;
        $updater = $this->createMock(SolrIndexUpdater::class);
        $updater->method('createDocument')->willReturnCallback(function () use (&$callCount): Document {
            ++$callCount;
            if (1 === $callCount) {
                throw new \RuntimeException('document creation failed');
            }

            return self::newSolrDocument();
        });

        $updateResult = $this->createMock(self::solrUpdateResultClass());
        $updateResult->method('getStatus')->willReturn(0);
        $updater->method('update')->willReturn($updateResult);

        $indexService = $this->createMock(SolrIndexService::class);
        $indexService->method('updater')->willReturn($updater);

        $progressHandler = $this->createStub(IndexerProgressHandler::class);
        $progressHandler->method('getStatus')->willReturn(IndexerStatus::empty());

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $this->config = $this->makeConfig();
        $indexer = new Indexer($progressHandler, $indexService, $logger);

        // Item 1 throws, item 2 succeeds
        $status = $indexer->doIndex([
            new ExtractedData('https://example.com/bad', 'Bad'),
            new ExtractedData('https://example.com/good', 'Good'),
        ], $this->config);

        $this->assertInstanceOf(IndexerStatus::class, $status);
    }

    // --- Interface boilerplate methods ---

    public function testIndexReturnsEmptyStatus(): void
    {
        $status = $this->makeIndexer()->index();
        $this->assertInstanceOf(IndexerStatus::class, $status);
    }

    public function testAbortDoesNotThrow(): void
    {
        $this->makeIndexer()->abort();
        $this->assertTrue(true);
    }

    public function testEnabledReturnsTrue(): void
    {
        $this->assertTrue($this->makeIndexer()->enabled());
    }

    public function testGetNameReturnsString(): void
    {
        $this->assertSame('rce-indexer', $this->makeIndexer()->getName());
    }

    public function testGetSourceReturnsEmptyStringBeforeDoIndex(): void
    {
        $this->assertSame('', $this->makeIndexer()->getSource());
    }

    public function testGetProgressHandlerReturnsHandler(): void
    {
        $handler = $this->createStub(IndexerProgressHandler::class);
        $handler->method('getStatus')->willReturn(IndexerStatus::empty());

        $indexer = $this->makeIndexer(progressHandler: $handler);
        $this->assertSame($handler, $indexer->getProgressHandler());
    }

    public function testSetProgressHandlerIsNoOp(): void
    {
        $indexer = $this->makeIndexer();
        $newHandler = $this->createStub(IndexerProgressHandler::class);
        $indexer->setProgressHandler($newHandler);
        // The original handler is not replaced (no-op by design)
        $this->assertTrue(true);
    }

    public function testRemoveIsNoOp(): void
    {
        $this->makeIndexer()->remove(['id1', 'id2']);
        $this->assertTrue(true);
    }
}
