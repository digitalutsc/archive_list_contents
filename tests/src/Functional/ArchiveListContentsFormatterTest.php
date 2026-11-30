<?php

namespace Drupal\Tests\archive_list_contents\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "List archive contents" file field formatter.
 *
 * @group archive_list_contents
 */
#[RunTestsInSeparateProcesses]
class ArchiveListContentsFormatterTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'archive_list_contents',
    'node',
    'file',
    'field',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    NodeType::create(['type' => 'resource', 'name' => 'Resource'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_archive',
      'entity_type' => 'node',
      'type' => 'file',
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_archive',
      'entity_type' => 'node',
      'bundle' => 'resource',
      'label' => 'Archive',
      'settings' => ['file_extensions' => 'zip pdf txt gz'],
    ])->save();
    $this->container->get('entity_display.repository')
      ->getViewDisplay('node', 'resource')
      ->setComponent('field_archive', ['type' => 'archive_list_contents'])
      ->save();
  }

  /**
   * Tests a zip: link, size and the list of its entries.
   */
  public function testListsArchiveContents() {
    $zip = $this->createZip('manual.zip', ['readme.txt', 'docs/guide.pdf']);
    $node = $this->createResource([$zip]);

    $this->drupalGet($node->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkExists('manual.zip');
    $this->assertSession()->pageTextContains('- ' . $zip->getSize() . ' bytes');
    $this->assertSession()->elementsCount('css', '.archivelist-readmore', 1);
    $this->assertSession()->elementTextContains('css', '.archivelist-readmore', 'readme.txt');
    $this->assertSession()->elementTextContains('css', '.archivelist-readmore', 'docs/guide.pdf');
  }

  /**
   * Tests a field with several archives: one list each.
   */
  public function testMultipleArchives() {
    $first = $this->createZip('first.zip', ['one.txt']);
    $second = $this->createZip('second.zip', ['two.txt', 'three.txt']);
    $node = $this->createResource([$first, $second]);

    $this->drupalGet($node->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkExists('first.zip');
    $this->assertSession()->linkExists('second.zip');
    $lists = $this->getSession()->getPage()->findAll('css', '.archivelist-readmore');
    $this->assertCount(2, $lists);
    $this->assertStringContainsString('one.txt', $lists[0]->getText());
    $this->assertStringNotContainsString('two.txt', $lists[0]->getText());
    $this->assertStringContainsString('two.txt', $lists[1]->getText());
    $this->assertStringContainsString('three.txt', $lists[1]->getText());
  }

  /**
   * Tests that the formatter attaches its library.
   */
  public function testLibraryAttached() {
    $node = $this->createResource([$this->createZip('manual.zip', ['readme.txt'])]);

    $this->drupalGet($node->toUrl());
    $this->assertSession()->responseContains('archive_list_contents/js/archive_list_contents.js');
    $this->assertSession()->responseContains('archive_list_contents/css/archive_list_contents.css');
    $this->assertSession()->responseContains('readmore.min.js');
  }

  /**
   * Tests that entry names are shown as text, never as HTML.
   *
   * Names inside a zip are chosen by whoever made it, so a name like
   * "<img src=x onerror=...>" must not reach the page as markup.
   */
  public function testEntryNamesAreEscaped() {
    $name = '<img src=x onerror=alert(document.domain)>.txt';
    $node = $this->createResource([$this->createZip('evil.zip', [$name, 'safe.txt'])]);

    $this->drupalGet($node->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementNotExists('css', '.archivelist-readmore img');
    $this->assertSession()->responseNotContains('<img src=x onerror=alert(document.domain)>');
    $this->assertSession()->elementTextContains('css', '.archivelist-readmore', $name);
    $this->assertSession()->elementTextContains('css', '.archivelist-readmore', 'safe.txt');
  }

  /**
   * Tests a file that is not a zip: link and size, no list, no error.
   */
  public function testNonArchiveFile() {
    $pdf = $this->createFile('report.pdf', '%PDF-1.4 not really a pdf');
    $zip = $this->createZip('manual.zip', ['readme.txt']);
    $node = $this->createResource([$pdf, $zip]);

    $this->drupalGet($node->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkExists('report.pdf');
    $this->assertSession()->pageTextContains('- ' . $pdf->getSize() . ' bytes');
    // Only the real zip gets a list.
    $this->assertSession()->elementsCount('css', '.archivelist-readmore', 1);
    $this->assertSession()->elementTextContains('css', '.archivelist-readmore', 'readme.txt');
  }

  /**
   * Tests a file whose data is missing on disk: link and size, no error.
   */
  public function testMissingFile() {
    $zip = $this->createZip('gone.zip', ['readme.txt']);
    $size = $zip->getSize();
    unlink($this->container->get('file_system')->realpath($zip->getFileUri()));
    $node = $this->createResource([$zip]);

    $this->drupalGet($node->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkExists('gone.zip');
    $this->assertSession()->pageTextContains('- ' . $size . ' bytes');
    $this->assertSession()->elementNotExists('css', '.archivelist-readmore');
  }

  /**
   * Creates a zip in public:// and its file entity.
   *
   * @param string $filename
   *   The file name.
   * @param string[] $entries
   *   Names of the files inside the zip.
   *
   * @return \Drupal\file\FileInterface
   *   The saved file entity.
   */
  protected function createZip(string $filename, array $entries): FileInterface {
    $path = $this->container->get('file_system')->realpath('public://') . '/' . $filename;
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === TRUE);
    foreach ($entries as $entry) {
      $zip->addFromString($entry, 'Contents of ' . $entry);
    }
    $zip->close();
    return $this->saveFile($filename);
  }

  /**
   * Creates a plain file in public:// and its file entity.
   *
   * @param string $filename
   *   The file name.
   * @param string $data
   *   The file contents.
   *
   * @return \Drupal\file\FileInterface
   *   The saved file entity.
   */
  protected function createFile(string $filename, string $data): FileInterface {
    file_put_contents($this->container->get('file_system')->realpath('public://') . '/' . $filename, $data);
    return $this->saveFile($filename);
  }

  /**
   * Saves a permanent file entity for a file in public://.
   *
   * @param string $filename
   *   The file name.
   *
   * @return \Drupal\file\FileInterface
   *   The saved file entity.
   */
  protected function saveFile(string $filename): FileInterface {
    $file = File::create([
      'uri' => 'public://' . $filename,
      'filename' => $filename,
    ]);
    $file->setPermanent();
    $file->save();
    return $file;
  }

  /**
   * Creates a published resource node with the given files.
   *
   * @param \Drupal\file\FileInterface[] $files
   *   The files, in field order.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved node.
   */
  protected function createResource(array $files): NodeInterface {
    $items = [];
    foreach ($files as $file) {
      $items[] = ['target_id' => $file->id(), 'display' => 1];
    }
    $node = Node::create([
      'type' => 'resource',
      'title' => 'Resource',
      'status' => NodeInterface::PUBLISHED,
      'field_archive' => $items,
    ]);
    $node->save();
    return $node;
  }

}
