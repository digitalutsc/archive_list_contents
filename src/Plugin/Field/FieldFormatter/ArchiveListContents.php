<?php

namespace Drupal\archive_list_contents\Plugin\Field\FieldFormatter;

use Drupal\Component\Utility\Html;
use Drupal\Core\Archiver\ArchiverException;
use Drupal\Core\Archiver\Zip;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Drupal\file\Plugin\Field\FieldFormatter\FileFormatterBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Plugin implementation of the 'archive_list_contents' formatter.
 *
 * @FieldFormatter(
 *   id = "archive_list_contents",
 *   label = @Translation("List archive contents"),
 *   field_types = {
 *     "file"
 *   }
 * )
 */
class ArchiveListContents extends FileFormatterBase {

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystem
   */
  protected $fileSystem;

  /**
   * {@inheritdoc}
   */
  public function __construct($plugin_id, $plugin_definition, $field_definition, array $settings, $label, $view_mode, array $third_party_settings, FileSystemInterface $file_system) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $label, $view_mode, $third_party_settings);
    $this->fileSystem = $file_system;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $plugin_id,
      $plugin_definition,
      $configuration['field_definition'],
      $configuration['settings'],
      $configuration['label'],
      $configuration['view_mode'],
      $configuration['third_party_settings'],
      $container->get('file_system'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode) {
    $element = [];

    $element['#attached']['library'][] = 'archive_list_contents/archive_list_contents';
    foreach ($this->getEntitiesToView($items, $langcode) as $delta => $file) {
      // Download link.
      $element[$delta][] = [
        '#theme' => 'file_link',
        '#file' => $file,
        '#cache' => [
          'tags' => $file->getCacheTags(),
        ],
      ];
      // File size.
      $element[$delta][] = [
        '#markup' => $this->t('<i> - @size bytes</i><br>', [
          '@size' => $file->getSize(),
        ]),
      ];

      // Contents: only for a zip that can be read. Anything else (not a zip,
      // missing on disk, a remote stream) keeps just the link and size.
      $fileList = $this->listArchive($file);
      if ($fileList === NULL) {
        continue;
      }
      $element[$delta]['archiveList'] = [
        '#type' => 'container',
        '#attributes' => [
          'class' => 'archivelist-readmore',
        ],
      ];
      // Entry names come from the uploaded archive, so they are escaped:
      // a name such as "<img src=x onerror=...>" is shown as text.
      $element[$delta]['archiveList'][] = [
        '#markup' => implode('<br>', array_map([Html::class, 'escape'], $fileList)),
      ];
    }

    return $element;
  }

  /**
   * Lists the entries of a zip file.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   *
   * @return string[]|null
   *   The entry names, or NULL if the file is not a readable zip.
   */
  protected function listArchive(FileInterface $file): ?array {
    $realpath = $this->fileSystem->realpath($file->getFileUri());
    if (!$realpath || !is_file($realpath)) {
      return NULL;
    }
    try {
      return (new Zip($realpath))->listContents();
    }
    catch (ArchiverException $e) {
      return NULL;
    }
  }

}
