<?php

declare(strict_types=1);

namespace Drupal\Tests\facets_year_range\Unit;

use Drupal\Core\Url;
use Drupal\facets\FacetInterface;
use Drupal\facets\Plugin\facets\processor\UrlProcessorHandler;
use Drupal\facets\Result\Result;
use Drupal\facets\UrlProcessor\UrlProcessorInterface;
use Drupal\facets_year_range\Plugin\facets\processor\YearRangeProcessor;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the year_range processor.
 *
 * @group facets_year_range
 */
class YearRangeProcessorTest extends UnitTestCase {

  /**
   * The processor under test.
   *
   * @var \Drupal\facets_year_range\Plugin\facets\processor\YearRangeProcessor
   */
  protected $processor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->processor = new YearRangeProcessor([], 'year_range', [
      'id' => 'year_range',
      'stages' => ['pre_query' => 60, 'build' => 20],
    ]);
  }

  /**
   * Tests a full range: both ends, by index and by name.
   */
  public function testFullRange(): void {
    $this->assertSame([
      [
        0 => '1990',
        1 => '2000',
        'min' => '1990',
        'max' => '2000',
      ],
    ], $this->preQuery(['(min:1990,max:2000)']));
  }

  /**
   * Tests a single year: the same value at both ends.
   */
  public function testSingleYear(): void {
    $this->assertSame([
      [
        0 => '2003',
        1 => '2003',
        'min' => '2003',
        'max' => '2003',
      ],
    ], $this->preQuery(['(min:2003,max:2003)']));
  }

  /**
   * Tests that a reversed range is passed on as given, not swapped.
   */
  public function testReversedRange(): void {
    $this->assertSame([
      [
        0 => '2010',
        1 => '2000',
        'min' => '2010',
        'max' => '2000',
      ],
    ], $this->preQuery(['(min:2010,max:2000)']));
  }

  /**
   * Tests a range with only a lower end: open up to 100 years from now.
   */
  public function testMinOnly(): void {
    $before = strtotime('+100 years');
    [$item] = $this->preQuery(['(min:1990,max:)']);
    $after = strtotime('+100 years');

    $this->assertSame(['min' => '1990'], array_diff_key($item, [0, 1]));
    $this->assertSame('1990', $item[0]);
    $this->assertMatchesRegularExpression('/^\d+$/', $item[1]);
    $this->assertGreaterThanOrEqual($before, (int) $item[1]);
    $this->assertLessThanOrEqual($after, (int) $item[1]);
  }

  /**
   * Tests a range with only an upper end: open down to 0.
   */
  public function testMaxOnly(): void {
    $this->assertSame([
      [
        0 => '0',
        1 => '2000',
        'max' => '2000',
      ],
    ], $this->preQuery(['(min:,max:2000)']));
  }

  /**
   * Tests a range with neither end: everything from 0 to 100 years from now.
   */
  public function testNoEnds(): void {
    [$item] = $this->preQuery(['(min:,max:)']);

    $this->assertSame([0, 1], array_keys($item));
    $this->assertSame('0', $item[0]);
    $this->assertGreaterThan(strtotime('+99 years'), (int) $item[1]);
  }

  /**
   * Tests that the range syntax is matched case-insensitively.
   */
  public function testCaseInsensitive(): void {
    $this->assertSame([
      [
        0 => '1990',
        1 => '2000',
        'min' => '1990',
        'max' => '2000',
      ],
    ], $this->preQuery(['(MIN:1990,Max:2000)']));
  }

  /**
   * Tests that values that are not a range become empty items.
   */
  public function testMalformedItems(): void {
    $this->assertSame(
      [[], [], [], []],
      $this->preQuery(['abc', '', '2003', 'min:1990,max:2000'])
    );
  }

  /**
   * Tests several active items: each is parsed on its own, keys are kept.
   */
  public function testSeveralItems(): void {
    $items = $this->preQuery([
      3 => '(min:1990,max:2000)',
      7 => 'abc',
    ]);

    $this->assertSame([3, 7], array_keys($items));
    $this->assertSame('1990', $items[3]['min']);
    $this->assertSame([], $items[7]);
  }

  /**
   * Tests a facet without active items.
   */
  public function testNoActiveItems(): void {
    $this->assertSame([], $this->preQuery([]));
  }

  /**
   * Tests that facets of other query types are left alone.
   *
   * A links widget on a string field resolves to search_api_string, whose
   * query type needs string items. Converting them to arrays made it throw a
   * TypeError (HTTP 500 on memory's crossed-site search).
   */
  public function testOtherQueryTypesUntouched(): void {
    foreach (['search_api_string', 'search_api_date', 'search_api_granular'] as $type) {
      $facet = $this->createMock(FacetInterface::class);
      $facet->method('getQueryType')->willReturn($type);
      $facet->expects($this->never())->method('getActiveItems');
      $facet->expects($this->never())->method('setActiveItems');
      $this->processor->preQuery($facet);
    }
  }

  /**
   * Tests that build() points every result at the placeholder range URL.
   */
  public function testBuildSetsPlaceholderUrl(): void {
    $facet = $this->createBuildFacet('year');
    $results = [
      new Result($facet, '1990', '1990', 2),
      new Result($facet, '2000', '2000', 1),
    ];
    $results[0]->setUrl(new Url('view.search.page', [], [
      'query' => [
        'f' => [
          'type:item',
          'year:(min:1980,max:1985)',
        ],
        'search_api_fulltext' => 'foo',
      ],
    ]));
    $results[1]->setUrl(new Url('view.search.page'));

    $built = $this->processor->build($facet, $results);

    $this->assertCount(2, $built);
    $placeholder = 'year:(min:__year_range_min__,max:__year_range_max__)';
    $this->assertSame([
      'f' => [0 => 'type:item', 2 => $placeholder],
      'search_api_fulltext' => 'foo',
    ], $built[0]->getUrl()->getOption('query'));
    $this->assertSame(
      ['f' => [$placeholder]],
      $built[1]->getUrl()->getOption('query')
    );
  }

  /**
   * Tests that build() keeps filters of facets whose alias starts the same.
   *
   * On memory, "publication_date" and "publication_date_range" are facets of
   * the same search page.
   */
  public function testBuildKeepsFiltersOfLongerAliases(): void {
    $facet = $this->createBuildFacet('publication_date');
    $result = new Result($facet, '2000', '2000', 1);
    $result->setUrl(new Url('view.search.page', [], [
      'query' => [
        'f' => [
          'publication_date_range:(min:1990,max:2000)',
          'publication_date:(min:1980,max:1985)',
          'publication_dates:x',
        ],
      ],
    ]));

    [$built] = $this->processor->build($facet, [$result]);

    $this->assertSame([
      'f' => [
        0 => 'publication_date_range:(min:1990,max:2000)',
        2 => 'publication_dates:x',
        3 => 'publication_date:(min:__year_range_min__,max:__year_range_max__)',
      ],
    ], $built->getUrl()->getOption('query'));
  }

  /**
   * Runs preQuery() on a range facet and returns its new active items.
   *
   * @param array $active_items
   *   The active items, as the URL processor sets them.
   *
   * @return array
   *   The active items after preQuery().
   */
  protected function preQuery(array $active_items): array {
    $facet = $this->createMock(FacetInterface::class);
    $facet->method('getQueryType')->willReturn('search_api_range');
    $facet->method('getActiveItems')->willReturn($active_items);
    $set = NULL;
    $facet->expects($this->once())
      ->method('setActiveItems')
      ->willReturnCallback(function (array $items) use (&$set) {
        $set = $items;
      });

    $this->processor->preQuery($facet);
    return $set;
  }

  /**
   * Creates a facet with a query string URL processor ("f", ":").
   *
   * @param string $alias
   *   The facet's URL alias.
   *
   * @return \Drupal\facets\FacetInterface
   *   The facet.
   */
  protected function createBuildFacet(string $alias): FacetInterface {
    $url_processor = $this->createMock(UrlProcessorInterface::class);
    $url_processor->method('getFilterKey')->willReturn('f');
    $url_processor->method('getSeparator')->willReturn(':');
    $handler = $this->createMock(UrlProcessorHandler::class);
    $handler->method('getProcessor')->willReturn($url_processor);

    $facet = $this->createMock(FacetInterface::class);
    $facet->method('getUrlAlias')->willReturn($alias);
    $facet->method('getProcessors')
      ->willReturn(['url_processor_handler' => $handler]);
    return $facet;
  }

}
