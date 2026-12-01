<?php

declare(strict_types=1);

namespace Atoolo\CrawlerIndexer\Tests;

use Atoolo\Search\Service\Indexer\SolrIndexUpdater;
use Solarium\QueryType\Update\Query\Document;
use Solarium\QueryType\Update\Result;

/**
 * The Solr types of the installed atoolo/search-bundle, so the updater mocks
 * fit every version composer.json allows: since 1.18 SolrIndexUpdater returns
 * IndexSchema2xDocument and SolrUpdateResult, before Solarium's Document and
 * Update\Result. The newer types extend the Solarium ones.
 */
trait SolrUpdaterTypes
{
    /**
     * @return class-string<Document>
     */
    private static function solrDocumentClass(): string
    {
        /** @var class-string<Document> $class */
        $class = self::solrUpdaterReturnType('createDocument');

        return $class;
    }

    private static function newSolrDocument(): Document
    {
        $class = self::solrDocumentClass();

        return new $class();
    }

    /**
     * @return class-string<Result>
     */
    private static function solrUpdateResultClass(): string
    {
        /** @var class-string<Result> $class */
        $class = self::solrUpdaterReturnType('update');

        return $class;
    }

    private static function solrUpdaterReturnType(string $method): string
    {
        $type = (new \ReflectionMethod(SolrIndexUpdater::class, $method))->getReturnType();
        if (!$type instanceof \ReflectionNamedType) {
            throw new \LogicException('SolrIndexUpdater::' . $method . '() has no single return type');
        }

        return $type->getName();
    }
}
