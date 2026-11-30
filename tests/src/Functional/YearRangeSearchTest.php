<?php

declare(strict_types=1);

namespace Drupal\Tests\facets_year_range\Functional;

use Drupal\facets\Entity\Facet;
use Drupal\Tests\facets\Functional\FacetsTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests year range facets on a search page.
 *
 * The test entities' "created" values are years (1990 ... 2010), like the
 * year fields that the production sites filter on.
 *
 * @group facets_year_range
 */
#[RunTestsInSeparateProcesses]
class YearRangeSearchTest extends FacetsTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'views',
    'search_api',
    'search_api_solr',
    'facets',
    'facets_year_range',
    'block',
    'facets_search_api_dependency',
  ];

  /**
   * The years of the test entities, keyed by their bundle.
   */
  const YEARS = [
    1990 => 'item',
    1995 => 'item',
    2000 => 'article',
    2003 => 'item',
    2010 => 'article',
  ];

  /**
   * {@inheritdoc}
   */
  public function setUp(): void {
    parent::setUp();

    $this->drupalLogin($this->adminUser);
    $this->setUpExampleStructure();
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('entity_test_mulrev_changed');
    foreach (self::YEARS as $year => $bundle) {
      $storage->create([
        'name' => 'Record ' . $year,
        'type' => $bundle,
        'category' => $bundle . '_category',
        'created' => $year,
      ])->save();
    }
    $this->assertEquals(5, $this->indexItems($this->indexId));

    // A year range facet, as on the sites' search pages.
    $this->createFacet('Year', 'year', 'created');
    $facet = Facet::load('year');
    $facet->setWidget('year_range', []);
    $facet->addProcessor([
      'processor_id' => 'year_range',
      'weights' => ['pre_query' => 60, 'build' => 20],
      'settings' => [],
    ]);
    $facet->save();
  }

  /**
   * Tests the results of range filters.
   */
  public function testRangeFilters(): void {
    $cases = [
      // A closed range.
      '(min:1995,max:2003)' => [1995, 2000, 2003],
      // A single year.
      '(min:2003,max:2003)' => [2003],
      // Only a lower end.
      '(min:2000,max:)' => [2000, 2003, 2010],
      // Only an upper end.
      '(min:,max:1995)' => [1990, 1995],
      // No ends.
      '(min:,max:)' => [1990, 1995, 2000, 2003, 2010],
      // A reversed range matches nothing.
      '(min:2003,max:1995)' => [],
    ];
    foreach ($cases as $range => $years) {
      $this->drupalGet('search-api-test-fulltext', [
        'query' => ['f' => ['year:' . $range]],
      ]);
      $this->assertResults($years, $range);
    }

    // Without a filter, everything is listed.
    $this->drupalGet('search-api-test-fulltext');
    $this->assertResults(array_keys(self::YEARS), 'no filter');
  }

  /**
   * Tests that a value that is not a range causes no server error.
   *
   * The processor turns such a value into an empty range. The Search API
   * database backend used here rejects it ("Query condition 't.created
   * BETWEEN ()' cannot be empty.", shown as a message, no results); Solr
   * turns it into "[* TO *]", any value.
   */
  public function testMalformedFilter(): void {
    foreach (['abc', '2003', '(min:abc,max:def)'] as $value) {
      $this->drupalGet('search-api-test-fulltext', [
        'query' => ['f' => ['year:' . $value]],
      ]);
      $this->assertSession()->statusCodeEquals(200);
    }
  }

  /**
   * Tests the widget: inputs, button, library and the URL for the script.
   */
  public function testWidget(): void {
    $this->drupalGet('search-api-test-fulltext');
    $this->assertFacetBlocksAppear();
    $assert = $this->assertSession();
    $assert->elementExists('css', '.facets-widget-year_range');
    $min = $assert->elementExists('css', 'input#year_min');
    $this->assertSame('year_min', $min->getAttribute('name'));
    $this->assertSame('From', $min->getAttribute('placeholder'));
    $this->assertSame('', (string) $min->getAttribute('value'));
    $max = $assert->elementExists('css', 'input#year_max');
    $this->assertSame('To', $max->getAttribute('placeholder'));
    $assert->elementExists('css', 'input#year-submit[value="Refine"]');
    $assert->responseContains('facets_year_range/js/year-range.js');

    $settings = $this->getDrupalSettings()['facets']['daterange']['year'];
    $this->assertSame('year', $settings['alias']);
    $this->assertStringContainsString(
      urlencode('year:(min:__year_range_min__,max:__year_range_max__)'),
      $settings['url']
    );

    // An active range fills the inputs and is replaced in the URL.
    $this->drupalGet('search-api-test-fulltext', [
      'query' => ['f' => ['year:(min:1990,max:2000)']],
    ]);
    $this->assertSame('1990', $assert->elementExists('css', 'input#year_min')->getAttribute('value'));
    $this->assertSame('2000', $assert->elementExists('css', 'input#year_max')->getAttribute('value'));
    $url = $this->getDrupalSettings()['facets']['daterange']['year']['url'];
    $this->assertStringNotContainsString(urlencode('(min:1990'), $url);
    $this->assertStringContainsString(urlencode('(min:__year_range_min__'), $url);

    // An open range leaves the missing end empty.
    $this->drupalGet('search-api-test-fulltext', [
      'query' => ['f' => ['year:(min:,max:2000)']],
    ]);
    $this->assertSame('', (string) $assert->elementExists('css', 'input#year_min')->getAttribute('value'));
    $this->assertSame('2000', $assert->elementExists('css', 'input#year_max')->getAttribute('value'));
  }

  /**
   * Tests a range together with another facet's filter.
   *
   * The other facet's alias starts with the year facet's alias, as
   * "publication_date" and "publication_date_range" do on memory. Its filter
   * must apply, and must stay in the URL the widget submits to.
   */
  public function testWithOtherFacet(): void {
    $this->createFacet('Type', 'year_type', 'type');

    $this->drupalGet('search-api-test-fulltext', [
      'query' => ['f' => ['year_type:item', 'year:(min:1990,max:2000)']],
    ]);
    $this->assertResults([1990, 1995], 'type and range');

    $url = $this->getDrupalSettings()['facets']['daterange']['year']['url'];
    $this->assertStringContainsString(urlencode('year_type:item'), $url);
    $this->assertStringNotContainsString(urlencode('(min:1990'), $url);
  }

  /**
   * Tests the year_range processor on a facet with a links widget.
   *
   * On memory, the year_range processor is enabled on a string facet with a
   * links widget (alias "publication_date"). Its pre_query stage turned the
   * filter into a [min, max] array, and the string query type threw a
   * TypeError: every ?f[]=publication_date:... URL returned HTTP 500.
   */
  public function testProcessorOnStringFacet(): void {
    $this->createFacet('Category', 'category', 'category');
    $facet = Facet::load('category');
    $facet->addProcessor([
      'processor_id' => 'year_range',
      'weights' => ['pre_query' => 60, 'build' => 20],
      'settings' => [],
    ]);
    $facet->save();
    $this->assertSame('search_api_string', Facet::load('category')->getQueryType());

    $this->drupalGet('search-api-test-fulltext', [
      'query' => ['f' => ['category:item_category']],
    ]);
    $this->assertResults([1990, 1995, 2003], 'category');

    $this->drupalGet('search-api-test-fulltext', [
      'query' => ['f' => ['category:article_category']],
    ]);
    $this->assertResults([2000, 2010], 'category');
  }

  /**
   * Asserts the search page lists exactly the records of the given years.
   *
   * @param int[] $years
   *   The years of the records that must be listed.
   * @param string $case
   *   A description of the request, for failure messages.
   */
  protected function assertResults(array $years, string $case): void {
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    if ($years) {
      $assert->pageTextContains('Displaying ' . count($years) . ' search results');
    }
    else {
      $assert->pageTextNotContains('Displaying');
    }
    foreach (array_keys(self::YEARS) as $year) {
      $listed = str_contains($this->getSession()->getPage()->getText(), 'Record ' . $year);
      $this->assertSame(in_array($year, $years, TRUE), $listed, "Record $year listed for $case.");
    }
  }

}
