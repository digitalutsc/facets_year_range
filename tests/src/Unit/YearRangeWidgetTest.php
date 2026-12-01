<?php

declare(strict_types=1);

namespace Drupal\Tests\facets_year_range\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Url;
use Drupal\facets\Entity\Facet;
use Drupal\facets\Result\Result;
use Drupal\facets_year_range\Plugin\facets\widget\YearRangeWidget;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the year_range widget.
 *
 * @group facets_year_range
 */
class YearRangeWidgetTest extends UnitTestCase {

  /**
   * The widget under test.
   *
   * @var \Drupal\facets_year_range\Plugin\facets\widget\YearRangeWidget
   */
  protected $widget;

  /**
   * The facet the widget builds.
   *
   * @var \Drupal\facets\Entity\Facet
   */
  protected $facet;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // URLs are rendered as "/<route>?<query>".
    $url_generator = $this->createMock(UrlGeneratorInterface::class);
    $url_generator->method('generateFromRoute')
      ->willReturnCallback(function ($route, $parameters, $options) {
        $query = isset($options['query'])
          ? '?' . http_build_query($options['query'])
          : '';
        return '/' . $route . $query;
      });
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    $container->set('url_generator', $url_generator);
    \Drupal::setContainer($container);

    $this->widget = new YearRangeWidget([], 'year_range', []);
    $this->widget->setStringTranslation($this->getStringTranslationStub());

    $this->facet = new Facet([
      'id' => 'year',
      'url_alias' => 'publication_year',
      'widget' => ['type' => 'year_range', 'config' => []],
    ], 'facets_facet');
  }

  /**
   * Tests that a facet without results gets no inputs.
   */
  public function testBuildWithoutResults(): void {
    $build = $this->widget->build($this->facet);

    $this->assertSame([], $build['#items']);
    $this->assertArrayNotHasKey('#attached', $build);
    $this->assertSame('year', $build['#attributes']['data-drupal-facet-id']);
  }

  /**
   * Tests the inputs, the button and the settings for the script.
   */
  public function testBuild(): void {
    $this->setResults();
    $build = $this->widget->build($this->facet);

    $this->assertSame(['min', 'max', 'refine'], array_keys($build['#items']));

    $min = $build['#items']['min'];
    $this->assertSame('textfield', $min['#type']);
    $this->assertSame('From', (string) $min['#title']);
    $this->assertNull($min['#value']);
    $this->assertSame([], $min['#theme_wrappers']);
    $this->assertSame([
      'class' => ['facet-yearpicker-min', 'facet-year-range'],
      'id' => 'year_min',
      'name' => 'year_min',
      'data-type' => 'year-range-min',
    ], array_diff_key($min['#attributes'], ['placeholder' => 1, 'aria-label' => 1]));
    $this->assertSame('From', (string) $min['#attributes']['placeholder']);
    $this->assertSame('From', (string) $min['#attributes']['aria-label']);

    $max = $build['#items']['max'];
    $this->assertSame('textfield', $max['#type']);
    $this->assertSame('To', (string) $max['#title']);
    $this->assertNull($max['#value']);
    $this->assertSame('year_max', $max['#attributes']['id']);
    $this->assertSame('year_max', $max['#attributes']['name']);
    $this->assertSame('year-range-max', $max['#attributes']['data-type']);
    $this->assertSame(
      ['facet-yearpicker-max', 'facet-year-range'],
      $max['#attributes']['class']
    );
    $this->assertSame('To', (string) $max['#attributes']['placeholder']);

    $refine = $build['#items']['refine'][0];
    $this->assertSame('submit', $refine['#type']);
    $this->assertSame('Refine', (string) $refine['#value']);
    $this->assertSame('year-submit', $refine['#attributes']['id']);
    $this->assertSame('datepicker-submit', $refine['#attributes']['data-type']);

    $this->assertSame(
      ['facets_year_range/year-range'],
      $build['#attached']['library']
    );
    // The URL of the first result (by key), with the placeholders.
    $this->assertSame([
      'alias' => 'publication_year',
      'url' => '/search?f%5B0%5D=publication_year%3A%28min%3A__year_range_min'
      . '__%2Cmax%3A__year_range_max__%29&year=1990',
    ], $build['#attached']['drupalSettings']['facets']['daterange']['year']);
    $this->assertSame('facet-inactive', $build['#attributes']['class'][0]);
  }

  /**
   * Tests that the inputs show the active range.
   */
  public function testBuildShowsActiveRange(): void {
    $this->setResults();
    $this->facet->setActiveItems([
      ['1990', '2000', 'min' => '1990', 'max' => '2000'],
    ]);
    $build = $this->widget->build($this->facet);

    $this->assertSame('1990', $build['#items']['min']['#value']);
    $this->assertSame('2000', $build['#items']['max']['#value']);
    $this->assertSame('facet-active', $build['#attributes']['class'][0]);
  }

  /**
   * Tests open ranges and malformed items: missing ends are left empty.
   */
  public function testBuildShowsOpenRange(): void {
    $this->setResults();
    $cases = [
      [[['1990', '4102444800', 'min' => '1990']], '1990', NULL],
      [[['0', '2000', 'max' => '2000']], NULL, '2000'],
      [[['0', '4102444800']], NULL, NULL],
      [[[]], NULL, NULL],
    ];
    foreach ($cases as [$active, $min, $max]) {
      $this->facet->setActiveItems($active);
      $build = $this->widget->build($this->facet);
      $this->assertSame($min, $build['#items']['min']['#value']);
      $this->assertSame($max, $build['#items']['max']['#value']);
    }
  }

  /**
   * Tests the query type and the required processor.
   */
  public function testQueryTypeAndRequiredProcessor(): void {
    $this->assertSame('range', $this->widget->getQueryType());
    $this->assertTrue($this->widget->isPropertyRequired('year_range', 'processors'));
    $this->assertFalse($this->widget->isPropertyRequired('year_range', 'settings'));
    $this->assertFalse($this->widget->isPropertyRequired('url_processor_handler', 'processors'));
  }

  /**
   * Tests the configuration form: show_numbers and the warning.
   */
  public function testConfigurationForm(): void {
    $form = $this->widget->buildConfigurationForm(
      [],
      $this->createMock(FormStateInterface::class),
      $this->facet
    );

    $this->assertSame('checkbox', $form['show_numbers']['#type']);
    $this->assertStringStartsWith(
      '<div class="messages messages--warning">To achieve the standard behavior',
      $form['warning']['#markup']
    );
  }

  /**
   * Sets three results, out of order, as the year_range processor builds them.
   *
   * Each URL also carries its own year, to tell which one the widget uses.
   */
  protected function setResults(): void {
    $query = [
      'f' => [
        'publication_year:(min:__year_range_min__,max:__year_range_max__)',
      ],
    ];
    $results = [];
    foreach ([2 => '2010', 0 => '1990', 1 => '2000'] as $key => $year) {
      $results[$key] = new Result($this->facet, $year, $year, 1);
      $results[$key]->setUrl(new Url('search', [], [
        'query' => $query + ['year' => $year],
      ]));
    }
    $this->facet->setResults($results);
  }

}
