<?php

namespace Pressmind;

use Pressmind\DB\Adapter\Pdo;
use Pressmind\Import\Agency;
use Pressmind\Import\Brand;
use Pressmind\Import\CategoryTree;
use Pressmind\Import\EarlyBird;
use Pressmind\Import\FileStorage as FileStorageImporter;
use Pressmind\Import\ImportInterface;
use Pressmind\Import\Itinerary;
use Pressmind\Import\ManualCheapestPrice;
use Pressmind\Import\MediaObjectDepublisher;
use Pressmind\Import\MediaObjectCheapestPrice;
use Pressmind\Import\MediaObjectData;
use Pressmind\Import\MediaObjectDiscount;
use Pressmind\Import\MediaObjectType;
use Pressmind\Import\MyContent;
use Pressmind\Import\Port;
use Pressmind\Import\Season;
use Pressmind\Import\StartingPointOptions;
use Pressmind\Import\WriteLock;
use Pressmind\Import\WriteLockUnavailableException;
use Pressmind\ORM\Object\ImportHash;
use Pressmind\ORM\Object\Import\Queue;
use Pressmind\Import\TouristicData;
use Pressmind\Log\Writer;
use Pressmind\ORM\Object\AbstractObject;
use Pressmind\ORM\Object\Attachment;
use Pressmind\ORM\Object\MediaObject;
use Pressmind\ORM\Object\Route;
use Pressmind\REST\Client;
use \Exception;
use Pressmind\Search\MongoDB\Indexer;
use Pressmind\System\EnvironmentValidation;
use Pressmind\System\SchemaMigratedException;

/**
 * Class Importer
 * @package Pressmind
 */
class Import
{

    /**
     * MediaObject relation names to skip in readRelations() before insertCheapestPrice(); only booking_packages are required.
     */
    private const READ_RELATIONS_EXCLUDE_FOR_CHEAPEST_PRICE = [
        'routes',
        'data',
        'my_contents',
        'touristic_base',
        'season',
        'brand',
        'insurance_group',
        'agencies',
        'manual_cheapest_prices',
        'manual_discounts',
    ];

    /**
     * @var Client
     */
    private $_client;

    /**
     * @var array
     */
    private $_log = [];

    /**
     * @var array
     */
    private $_errors = [];

    private $_import_type = null;

    /**
     * @var float
     */
    private $_start_time;

    /**
     * @var float
     */
    private $_overall_start_time;

    /**
     * @var array
     */
    private $_imported_ids = [];

    /**
     * IDs that were actually changed (hash differed from previous import).
     * Unlike _imported_ids this excludes hash-skipped objects.
     * @var array
     */
    private $_changed_ids = [];

    /**
     * @var array Category tree IDs imported in this run (for hash cleanup)
     */
    private $_imported_category_tree_ids = [];

    /**
     * @var array Cached config for performance
     */
    private $_config = null;

    /**
     * @var Pdo Cached database adapter for performance
     */
    private $_db = null;

    /**
     * True only when ID retrieval from API (getIDsToImport / _importIds) completed without exception.
     * When false, orphan removal is skipped to avoid deleting all objects on API failure.
     * @var bool
     */
    private $_api_import_successful = false;

    /**
     * True when the current run is resuming from a previously crashed import.
     * @var bool
     */
    private $_is_resuming = false;

    /**
     * Static flags to track which global imports have been executed in current session.
     * Prevents redundant API calls for Brand, Season, Port, Powerfilter, EarlyBird.
     * @var array
     */
    private static $_globalImportsExecuted = [
        'brand' => false,
        'season' => false,
        'port' => false,
        'powerfilter' => false,
        'earlybird' => false,
    ];

    /**
     * Insurance IDs already imported in this run. Used to skip redundant insurance_group imports
     * when multiple media objects share the same insurances.
     * @var array
     */
    private static $_importedInsuranceIds = [];

    /**
     * Reset global import flags (useful for testing or long-running processes)
     */
    public static function resetGlobalImportFlags()
    {
        self::$_globalImportsExecuted = [
            'brand' => false,
            'season' => false,
            'port' => false,
            'powerfilter' => false,
            'earlybird' => false,
        ];
        self::$_importedInsuranceIds = [];
    }

    /**
     * Importer constructor.
     * @param string $importType
     * @throws Exception
     */
    public function __construct($importType = 'fullimport')
    {
        $this->_start_time = microtime(true);
        $this->_overall_start_time = microtime(true);
        
        // Cache config and db for performance (avoid repeated Registry lookups)
        $this->_config = Registry::getInstance()->get('config');
        $this->_db = Registry::getInstance()->get('db');
        
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::__construct()', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        $this->_client = Registry::getInstance()->get('rest_client') ?? new Client();
        $this->_import_type = $importType;
        $this->checkLegacyIssues();
        Writer::cleanup();
    }

    /**
     * Checks for legacy/upgrade issues and aborts the import.
     * @return void
     * @throws Exception
     */
    public function checkLegacyIssues(){
        $config = $this->_config;
        if(isset($config['data']['search_mongodb']['search']['touristic']['departure_offset_from']) || isset($config['data']['search_mongodb']['search']['touristic']['departure_offset_to'])){
            throw new Exception('Legacy config issue detected: search_mongodb.touristic.departure_offset_from and search_mongodb.touristic.departure_offset_to is not longer supported. Please remove this keys and configure this in data.touristic.date_filter instead.'."\n");
        }

        // Hint for schema migration feature (CLI only)
        if(php_sapi_name() === 'cli' && !isset($config['data']['schema_migration']['mode'])){
            trigger_error(
                'Schema migration feature: New fields from Pressmind are logged but ignored (log_only mode). ' .
                'Set data.schema_migration.mode to "auto" in config to enable automatic ' .
                'field synchronization.',
                E_USER_NOTICE
            );
        }
    }

    /**
     * @return array
     */
    public function getImportedIds(){
        return $this->_imported_ids;
    }

    /**
     * Returns only IDs that were actually changed during this import run
     * (i.e. hash differed from previous import, so a full re-import was performed).
     * @return array
     */
    public function getChangedIds(){
        return $this->_changed_ids;
    }

    /**
     * @return bool true when the current run is resuming from a previously crashed import
     */
    public function isResuming(): bool
    {
        return $this->_is_resuming;
    }

    /**
     * Transitively resolves primary media object IDs affected by changed non-primary objects.
     * Walks up the ObjectLink chain (child -> parent) until all reachable primary types are found.
     * Example: Cabin(2193) changed -> Ship(2194) -> Cruise(2445, primary) => returns [cruise_id].
     *
     * @param int $maxDepth Safety limit for traversal depth (default 10)
     * @return int[] Deduplicated primary media object IDs
     */
    public function getAffectedPrimaryIds(int $maxDepth = 10): array
    {
        $config = $this->_config;
        $primaryTypeIds = $config['data']['primary_media_type_ids'] ?? [];
        if (empty($primaryTypeIds) || empty($this->_changed_ids)) {
            return [];
        }

        $changedNonPrimary = [];
        if (!empty($this->_changed_ids)) {
            $placeholders = implode(',', array_map('intval', $this->_changed_ids));
            $rows = $this->_db->fetchAll(
                'SELECT id, id_object_type FROM pmt2core_media_objects WHERE id IN (' . $placeholders . ')'
            );
            foreach ($rows as $row) {
                if (!in_array((int) $row->id_object_type, $primaryTypeIds, true)) {
                    $changedNonPrimary[] = (int) $row->id;
                }
            }
        }

        if (empty($changedNonPrimary)) {
            return [];
        }

        $seeds = $changedNonPrimary;
        $visited = [];
        $primaryHits = [];

        for ($depth = 0; $depth < $maxDepth && !empty($seeds); $depth++) {
            $seedPlaceholders = implode(',', $seeds);
            $parentRows = $this->_db->fetchAll(
                'SELECT DISTINCT ol.id_media_object, mo.id_object_type '
                . 'FROM pmt2core_media_object_object_links ol '
                . 'JOIN pmt2core_media_objects mo ON mo.id = ol.id_media_object '
                . 'WHERE ol.id_media_object_link IN (' . $seedPlaceholders . ')'
            );

            $nextSeeds = [];
            foreach ($parentRows as $row) {
                $parentId = (int) $row->id_media_object;
                $parentType = (int) $row->id_object_type;

                if (isset($visited[$parentId])) {
                    continue;
                }
                $visited[$parentId] = true;

                if (in_array($parentType, $primaryTypeIds, true)) {
                    $primaryHits[$parentId] = true;
                } else {
                    $nextSeeds[] = $parentId;
                }
            }
            $seeds = $nextSeeds;
        }

        return array_keys($primaryHits);
    }

    /**
     * @param integer|null $id_pool
     * @param array|null $allowed_object_types
     * @param array|null $allowed_visibilities
     * @throws Exception
     */
    public function import($id_pool = null, $allowed_object_types = null, $allowed_visibilities = null)
    {
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::import()', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        $this->_api_import_successful = false;

        $pendingCount = Queue::count();
        if ($pendingCount > 0) {
            $originalSource = Queue::getSource();
            $this->_is_resuming = true;
            if ($originalSource !== null && $originalSource !== $this->_import_type) {
                $this->_import_type = $originalSource;
            }
            $this->_log[] = Writer::write(
                $this->_getElapsedTimeAndHeap() . ' Importer::import(): Resuming previous ' . $this->_import_type . ' (' . $pendingCount . ' pending objects in queue)',
                Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO
            );
        } else {
            try {
                $this->getIDsToImport($id_pool, $allowed_object_types, $allowed_visibilities);
                $this->_api_import_successful = true;
            } catch (Exception $e) {
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::import(): API ID retrieval failed: ' . $e->getMessage(), Writer::OUTPUT_BOTH, 'import', Writer::TYPE_ERROR);
                $this->_errors[] = '[API] Importer::import(): API ID retrieval failed: ' . $e->getMessage();
            }
        }

        $this->importMediaObjectsFromFolder();
        $this->importFileStorageIfEnabled();
        $this->removeOrphans();
        $valid_tree_ids = array_unique(array_map('strval', $this->_imported_category_tree_ids));
        if (!empty($valid_tree_ids)) {
            ImportHash::deleteOrphans('category_tree', $valid_tree_ids);
        }
        if ($this->_import_type === 'fullimport' || $this->_import_type === 'sync') {
            ImportHash::store('indexing', 'config', $this->_getIndexingConfigHash());
        }
    }

    /**
     * Full import only: sync Pressmind FileStorage metadata into pmt2core_attachments when enabled.
     */
    private function importFileStorageIfEnabled(): void
    {
        if ($this->_import_type !== 'fullimport') {
            return;
        }
        $config = $this->_config ?? Registry::getInstance()->get('config');
        if (empty($config['file_storage']['import_enabled'])) {
            return;
        }
        try {
            $fileStorageImporter = new FileStorageImporter(false, null, true);
            $fileStorageImporter->import();
            foreach ($fileStorageImporter->getLog() as $line) {
                if ($line !== null && $line !== '') {
                    $this->_log[] = $line;
                }
            }
            foreach ($fileStorageImporter->getErrors() as $err) {
                $this->_errors[] = $err;
            }
        } catch (Exception $e) {
            $this->_errors[] = '[FileStorage] ' . $e->getMessage();
            $this->_log[] = Writer::write(
                $this->_getElapsedTimeAndHeap() . ' Importer::importFileStorageIfEnabled() failed: ' . $e->getMessage(),
                Writer::OUTPUT_BOTH,
                'import',
                Writer::TYPE_ERROR
            );
        }
    }

    /**
     * Load a media object from the database for cheapest-price rebuild and object-cache refresh.
     * Object cache must be skipped: a stale Redis OBJECT snapshot can still contain booking
     * packages that custom import hooks have already replaced in MySQL.
     *
     * @param int|string $id_media_object
     * @return MediaObject
     * @throws Exception
     */
    private function loadMediaObjectForCheapestPrice($id_media_object)
    {
        $media_object = new MediaObject($id_media_object, false, true);
        $media_object->setReadRelations(true);
        $media_object->readRelations(self::READ_RELATIONS_EXCLUDE_FOR_CHEAPEST_PRICE);
        return $media_object;
    }

    /**
     * Run MongoDB, Calendar, and OpenSearch indexers immediately for one media object.
     * When $id_object_type is set, skips all indexers if that type is not in search_mongodb.search.build_for.
     *
     * @param int|string $id_media_object
     * @param int|string|null $id_object_type
     */
    private function _indexMediaObject($id_media_object, $id_object_type = null)
    {
        $config = $this->_config;
        $build_for = $config['data']['search_mongodb']['search']['build_for'] ?? [];
        if ($id_object_type !== null && $id_object_type !== '' && !isset($build_for[$id_object_type])) {
            return;
        }
        if (isset($config['data']['search_mongodb']['enabled']) && $config['data']['search_mongodb']['enabled'] === true) {
            try {
                $indexer = new \Pressmind\Search\MongoDB\Indexer($config['data']['search_mongodb']);
                $indexer->upsertMediaObject($id_media_object);
                $calendar = new \Pressmind\Search\MongoDB\Calendar($config['data']['search_mongodb']);
                $calendar->upsertMediaObject($id_media_object);
            } catch (\Throwable $e) {
                $this->_errors[] = '[MongoDB] ' . $e->getMessage();
            }
        }
        if (isset($config['data']['search_opensearch']['enabled']) && $config['data']['search_opensearch']['enabled'] === true) {
            try {
                $indexer = new \Pressmind\Search\OpenSearch\Indexer($config['data']['search_opensearch']);
                $indexer->upsertMediaObject($id_media_object);
            } catch (\Throwable $e) {
                $this->_errors[] = '[OpenSearch] ' . $e->getMessage();
            }
        }
    }

    /**
     * Rebuild all search indexes from the committed database state.
     *
     * The MediaObject instance used during import may still contain relations that were
     * loaded before MediaObjectData was imported. A fresh, cache-free instance prevents
     * incomplete fulltext rows from being generated from that stale relation state.
     *
     * @param int|string $id_media_object
     */
    private function _indexMediaObjectFromDatabase($id_media_object)
    {
        $media_object = new MediaObject($id_media_object, false, true);
        $media_object->createSearchIndex();
        $this->_indexMediaObject($id_media_object, $media_object->id_object_type);
    }

    /**
     * @param $id_pool
     * @param $allowed_object_types
     * @param $allowed_visibilities
     * @return void
     * @throws Exception
     */
    public function getIDsToImport($id_pool = null, $allowed_object_types = null, $allowed_visibilities = null){
        $conf = $this->_config;
        if(is_null($allowed_object_types)) {
            $allowed_object_types = array_keys($conf['data']['media_types']);
            if(!empty($conf['data']['primary_media_type_ids'])) {
                $allowed_object_types = $conf['data']['primary_media_type_ids'];
            }
        }
        foreach ($allowed_object_types as $allowed_object_type) {
            if(is_null($allowed_visibilities)) {
                $allowed_visibilities = $conf['data']['media_types_allowed_visibilities'][$allowed_object_type];
            }
            if(is_array($allowed_visibilities)) {
                foreach ($allowed_visibilities as $allowed_visibility) {
                    $params = [
                        'id_media_object_type' => $allowed_object_type,
                        'visibility' => $allowed_visibility
                    ];
                    if (!is_null($id_pool)) {
                        $params['id_pool'] = intval($id_pool);
                    }
                    $this->_importIds(0, $params);
                }
            }
        }
    }

    /**
     * @param int $startIndex
     * @param array $params
     * @param int $numItems
     * @throws Exception
     */
    private function _importIds($startIndex, $params, $numItems = 50)
    {
        $log_params = 'id_media_object_type=' . $params['id_media_object_type']. ', visibility=' . $params['visibility'];
        if(isset( $params['id_pool'])) {
            $log_params .= ', id_pool=' .  $params['id_pool'];
        }
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::_importIds(' . $log_params . ')', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        $params['startIndex'] = $startIndex;
        $params['numItems'] = $numItems;
        $response = $this->_client->sendRequest('Text', 'search', $params);
        $action = ($this->_import_type === 'fullimport_touristic') ? 'touristic' : 'mediaobject';
        foreach ($response->result as $item) {
            Queue::addToQueue($item->id_media_object, $this->_import_type, $action);
        }
        if (count($response->result) >= $numItems && $startIndex < $response->count) {
            $nextStartIndex = $startIndex + $numItems;
            $this->_importIds($nextStartIndex, $params, $numItems);
        }
    }


    /**
     * @throws Exception
     */
    public function importMediaObjectsFromFolder()
    {
        $config = $this->_config;
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObjectsFromFolder()', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        $ids = $this->getMediaObjectsFromFolder();
        foreach ($ids as $id_media_object) {
            $import_linked_media_objects = false;
            if(!empty($config['data']['primary_media_type_ids'])) {
                $import_linked_media_objects = true;
            }
            if ($this->importMediaObject($id_media_object, $import_linked_media_objects)) {
                Queue::remove($id_media_object);
                $this->_imported_ids[] = $id_media_object;
            }
        }
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . 'Fullimport finished', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
    }

    /**
     * @deprecated Use Queue::getAllPending() directly instead. This method is kept for backward compatibility.
     * @return array
     * @throws Exception
     */
    public function getMediaObjectsFromFolder()
    {
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::getMediaObjectsFromFolder()', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        return Queue::getAllPending();
    }

    /**
     * @param array $media_object_ids
     * @param bool $import_linked_objects
     * @param bool $force ignore hash, full import
     * @throws Exception
     */
    public function importMediaObjectsFromArray($media_object_ids, $import_linked_objects = true, $force = false)
    {
        foreach ($media_object_ids as $media_object_id) {
            try {
                $this->importMediaObject($media_object_id, $import_linked_objects, $force);
            } catch (WriteLockUnavailableException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $this->_errors[] = '[FatalImportError] MediaObject ' . $media_object_id . ': ' . $e->getMessage();
                $this->_log[] = Writer::write(
                    'FATAL: importMediaObject(' . $media_object_id . ') threw uncaught exception: ' . $e->getMessage(),
                    Writer::OUTPUT_BOTH, 'import', Writer::TYPE_ERROR
                );
                $this->_db->rollback();
            }
            $this->_imported_ids[] = $media_object_id;
        }
    }

    /**
     * Import touristic data only for multiple media objects (without reimporting the full media object).
     * This method iterates over an array of media object IDs and calls importTouristicDataOnly for each.
     *
     * @param array $media_object_ids Array of media object IDs
     * @return void
     * @throws Exception
     */
    public function importTouristicDataFromArray($media_object_ids)
    {
        foreach ($media_object_ids as $media_object_id) {
            $this->importTouristicDataOnly($media_object_id);
            $this->_imported_ids[] = $media_object_id;
        }
    }

    /**
     * Process all pending queue entries.
     * Each entry is processed individually with try-catch-finally to ensure
     * the queue entry is removed after processing, except when another writer is busy.
     *
     * @return array Array of processed media object IDs
     * @throws Exception
     */
    public function processQueue()
    {
        $entries = Queue::getAllPendingWithAction();
        $ids = array_column($entries, 'id_media_object');

        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importing queue entries: ' . implode(',', $ids), Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);

        if (empty($entries)) {
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' No media_objects found in queue', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
            return [];
        }

        $processed_ids = [];
        foreach ($entries as $entry) {
            $id = $entry['id_media_object'];
            $action = $entry['action'];
            $retry = false;

            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Processing media object ' . $id . ' with action: ' . $action, Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);

            try {
                switch ($action) {
                    case 'touristic':
                        $this->importTouristicDataOnly($id);
                        break;
                    case 'depublish':
                        $result = (new MediaObjectDepublisher())->depublish($id);
                        if ($result->hasErrors()) {
                            foreach ($result->getErrors() as $idMediaObject => $errors) {
                                foreach ($errors as $target => $message) {
                                    $this->_errors[] = '[Depublish] ' . $idMediaObject . ' ' . $target . ': ' . $message;
                                }
                            }
                        }
                        break;
                    case 'mediaobject':
                    default:
                        $this->importMediaObject($id);
                        break;
                }
            } catch (WriteLockUnavailableException $e) {
                $retry = true;
                $this->_log[] = Writer::write('Import busy for ' . $id . '; keeping the queue entry for retry.', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
            } catch (SchemaMigratedException $e) {
                Queue::remove($id);
                throw $e;
            } catch (Exception $e) {
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Import failed for ' . $id . ': ' . $e->getMessage(), Writer::OUTPUT_BOTH, 'import', Writer::TYPE_ERROR);
                $this->_errors[] = '[Import] Import failed for ' . $id . ': ' . $e->getMessage();
            } finally {
                if (!$retry) {
                    Queue::remove($id);
                }
            }

            if ($retry) {
                continue;
            }
            $this->_imported_ids[] = $id;
            $processed_ids[] = $id;
        }

        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Queue processing done.', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        return $processed_ids;
    }

    /**
     * Import only touristic data for a single media object.
     * This method does NOT delete or reimport the media object itself - only the touristic data
     * (booking packages, prices, etc.) is updated. Custom import hooks are executed.
     *
     * Use this for fast touristic data updates without reimporting media object content,
     * images, routes, etc.
     *
     * @param int $id_media_object
     * @return bool
     * @throws Exception
     */
    public function importTouristicDataOnly($id_media_object)
    {
        return WriteLock::run($this->_db, $this->_config['database']['dbname'] ?? '', function () use ($id_media_object) {
            return $this->_importTouristicDataOnly($id_media_object);
        }, (int)($this->_config['data']['import']['write_lock_timeout'] ?? 10));
    }

    protected function _importTouristicDataOnly($id_media_object)
    {
        $id_media_object = intval($id_media_object);
        $config = $this->_config;
        $this->_start_time = microtime(true);
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . '--------------------------------------------------------------------------------', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . ')', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        try {
            $media_object = new MediaObject($id_media_object);
        } catch (Exception $e) {
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . '): Media object not found: ' . $e->getMessage(), Writer::OUTPUT_BOTH, 'import', Writer::TYPE_ERROR);
            $this->_errors[] = '[TouristicDataOnly] Importer::importTouristicDataOnly(' . $id_media_object . '): Media object not found: ' . $e->getMessage();
            return false;
        }
        if (empty($media_object->id)) {
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . '): Media object does not exist in database', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_ERROR);
            $this->_errors[] = '[TouristicDataOnly] Importer::importTouristicDataOnly(' . $id_media_object . '): Media object does not exist in database';
            return false;
        }
        $id_object_type = $media_object->id_object_type;
        $this->_db->beginTransaction();
        try {
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . '): deleting old touristic data (bulk)', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        MediaObject::deleteTouristic($id_media_object);
        $this->_db->delete('pmt2core_cheapest_price_speed', ['id_media_object = ?', $id_media_object]);
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . '): executing custom import hooks', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        if (isset($config['data']['media_type_custom_import_hooks'][$id_object_type]) &&
            is_array($config['data']['media_type_custom_import_hooks'][$id_object_type])) {
            foreach ($config['data']['media_type_custom_import_hooks'][$id_object_type] as $custom_import_class_name) {
                $custom_import_class = new $custom_import_class_name($id_media_object);
                $custom_import_class->import();
                foreach ($custom_import_class->getLog() as $log) {
                    Writer::write($log, WRITER::OUTPUT_FILE, 'custom_import_hook', WRITER::TYPE_INFO);
                }
                foreach ($custom_import_class->getErrors() as $error) {
                    Writer::write($error, WRITER::OUTPUT_BOTH, 'custom_import_hook', WRITER::TYPE_ERROR);
                    $this->_errors[] = '[CustomImportHook] ' . $error;
                }
                if (method_exists($custom_import_class, 'getWarnings')) {
                    foreach ($custom_import_class->getWarnings() as $warning) {
                        Writer::write($warning, WRITER::OUTPUT_BOTH, 'custom_import_hook', WRITER::TYPE_WARNING);
                        $this->_errors[] = '[CustomImportHook] ' . $warning;
                    }
                }
            }
        }
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . '): recalculating cheapest price', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        $media_object = $this->loadMediaObjectForCheapestPrice($id_media_object);
        $media_object->insertCheapestPrice();
        $this->_db->commit();
        } catch (Exception $e) {
            $this->_db->rollback();
            $this->_log[] = Writer::write(
                'TRANSACTION ROLLBACK for importTouristicDataOnly(' . $id_media_object . '): ' . $e->getMessage()
                . "\n" . 'Exception in: ' . $e->getFile() . ':' . $e->getLine()
                . "\n" . $e->getTraceAsString(),
                Writer::OUTPUT_BOTH,
                'import',
                Writer::TYPE_ERROR
            );
            $this->_errors[] = '[TransactionRollback] TRANSACTION ROLLBACK for importTouristicDataOnly(' . $id_media_object . '): ' . $e->getMessage();
            return false;
        }
        if ($config['cache']['enabled'] == true && in_array('OBJECT', $config['cache']['types'])) {
            $media_object->updateCache($id_media_object);
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . '): Cache has been updated', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        }
        if (isset($config['data']['search_mongodb']['enabled']) && $config['data']['search_mongodb']['enabled'] === true) {
            try {
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . '): createMongoDBIndex', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
                $media_object->createMongoDBIndex();
            } catch (Exception $e) {
                $this->_log[] = 'Error during creating MongoDBIndex: ' . $e->getMessage();
                $this->_errors[] = '[MongoDB] Error during creating MongoDBIndex: ' . $e->getMessage();
            }
            try {
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . '): createMongoDBCalendar', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
                $media_object->createMongoDBCalendar();
            } catch (Exception $e) {
                $this->_log[] = 'Error during creating createMongoDBCalendar: ' . $e->getMessage();
                $this->_errors[] = '[MongoDB] Error during creating createMongoDBCalendar: ' . $e->getMessage();
            }
        }
        if (isset($config['data']['search_opensearch']['enabled']) && $config['data']['search_opensearch']['enabled'] === true) {
            try {
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . '): createOpenSearchIndex', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
                $media_object->createOpenSearchIndex();
            } catch (Exception $e) {
                $this->_log[] = 'Error during creating OpenSearch: ' . $e->getMessage();
                $this->_errors[] = '[OpenSearch] Error during creating OpenSearch: ' . $e->getMessage();
            }
        }
        unset($media_object);
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importTouristicDataOnly(' . $id_media_object . '): Objects removed from heap', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . '--------------------------------------------------------------------------------', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        $overall_time_elapsed = number_format(microtime(true) - $this->_overall_start_time, 4) . ' sec';
        $this->_log[] = Writer::write('Total import time: ' . $overall_time_elapsed, Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        return true;
    }

    /**
     * @param int $id_media_object
     * @param $import_linked_objects
     * @return bool
     * @throws Exception
     */
    public function importMediaObject($id_media_object, $import_linked_objects = true, $force = false)
    {
        return WriteLock::run($this->_db, $this->_config['database']['dbname'] ?? '', function () use ($id_media_object, $import_linked_objects, $force) {
            return $this->_importMediaObject($id_media_object, $import_linked_objects, $force);
        }, (int)($this->_config['data']['import']['write_lock_timeout'] ?? 10));
    }

    protected function _importMediaObject($id_media_object, $import_linked_objects = true, $force = false)
    {
        global $_RUNTIME_IMPORTED_IDS;
        $id_media_object = intval($id_media_object);

        if(!empty($_RUNTIME_IMPORTED_IDS) && in_array($id_media_object, $_RUNTIME_IMPORTED_IDS)){
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . '--------------------------------------------------------------------------------', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . ') is already imported in this run', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
            return true;
        }
        $_RUNTIME_IMPORTED_IDS[] = $id_media_object;

        $config = $this->_config;
        $this->_start_time = microtime(true);
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . '--------------------------------------------------------------------------------', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . ')', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): REST Request started', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);

        try {
            $touristicOrigins = isset($config['data']['touristic']['origins']) && !empty($config['data']['touristic']['origins']) ? $config['data']['touristic']['origins'] : [0];
            $response = $this->_client->sendRequest('Text', 'getById', ['ids' => $id_media_object, 'withTouristicData' => 1, 'withDynamicData' => 1, 'byTouristicOrigin' => implode(',', $touristicOrigins)]);
        } catch (Exception $e) {
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): REST Request failed: ' . $e->getMessage(), Writer::OUTPUT_BOTH, 'import', Writer::TYPE_ERROR);
            $response = null;
        }

        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): REST Request done', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);

        $import_error = false;

        if (is_array($response) && count($response) > 0) {
            $newHash = hash('sha256', json_encode($response));
            $forceImport = ($this->_import_type === 'fullimport' || $force);
            if (!$forceImport && !ImportHash::hasChanged((string) $id_media_object, 'media_object', $newHash)) {
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): hash unchanged, skipping full import', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
                $linked_ids = $this->extractLinkedObjectIds($response);
                if (!empty($linked_ids)) {
                    $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): checking linked objects', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
                    $this->importMediaObjectsFromArray($linked_ids);
                }
                $disable_touristic_data_import = (isset($config['data']['touristic']['disable_touristic_data_import']) && in_array($response[0]->id_media_objects_data_type, $config['data']['touristic']['disable_touristic_data_import']));
                $has_my_content = (false == $disable_touristic_data_import && isset($config['data']['touristic']['my_content_class_map']) && isset($response[0]->my_contents_to_media_object) && is_array($response[0]->my_contents_to_media_object));
                $has_media_type_hooks = (isset($config['data']['media_type_custom_import_hooks'][$response[0]->id_media_objects_data_type]) && is_array($config['data']['media_type_custom_import_hooks'][$response[0]->id_media_objects_data_type]));
                $has_custom_hooks = $has_my_content || $has_media_type_hooks;
                if ($has_custom_hooks) {
                    try {
                        $this->_db->beginTransaction();
                        if ($has_my_content) {
                            foreach ($response[0]->my_contents_to_media_object as $my_content) {
                                if (isset($config['data']['touristic']['my_content_class_map'][$my_content->id_my_content])) {
                                    $touristic_class_name = $config['data']['touristic']['my_content_class_map'][$my_content->id_my_content];
                                    $custom_importer = new $touristic_class_name($my_content, $id_media_object);
                                    $custom_importer->import();
                                    foreach ($custom_importer->getLog() as $log) {
                                        Writer::write($log, Writer::OUTPUT_FILE, 'my_content_class_map', Writer::TYPE_INFO);
                                    }
                                    foreach ($custom_importer->getErrors() as $error) {
                                        Writer::write($error, Writer::OUTPUT_FILE, 'my_content_class_map', Writer::TYPE_ERROR);
                                        $this->_errors[] = '[MyContent] ' . $error;
                                    }
                                }
                            }
                        }
                        if ($has_media_type_hooks) {
                            foreach ($config['data']['media_type_custom_import_hooks'][$response[0]->id_media_objects_data_type] as $custom_import_class_name) {
                                $custom_import_class = new $custom_import_class_name($id_media_object);
                                $custom_import_class->import();
                                foreach ($custom_import_class->getLog() as $log) {
                                    Writer::write($log, Writer::OUTPUT_FILE, 'custom_import_hook', Writer::TYPE_INFO);
                                }
                                foreach ($custom_import_class->getErrors() as $error) {
                                    Writer::write($error, Writer::OUTPUT_BOTH, 'custom_import_hook', Writer::TYPE_ERROR);
                                    $this->_errors[] = '[CustomImportHook] ' . $error;
                                }
                                if (method_exists($custom_import_class, 'getWarnings')) {
                                    foreach ($custom_import_class->getWarnings() as $warning) {
                                        Writer::write($warning, Writer::OUTPUT_BOTH, 'custom_import_hook', Writer::TYPE_WARNING);
                                        $this->_errors[] = '[CustomImportHook] ' . $warning;
                                    }
                                }
                            }
                        }
                        $media_object = $this->loadMediaObjectForCheapestPrice($id_media_object);
                        $media_object->insertCheapestPrice();
                        $this->_db->commit();
                    } catch (Exception $e) {
                        $this->_db->rollback();
                        $this->_log[] = Writer::write('TRANSACTION ROLLBACK (hash-skip hooks): ' . $e->getMessage(), Writer::OUTPUT_BOTH, 'import', Writer::TYPE_ERROR);
                        $this->_errors[] = '[TransactionRollback] ' . $e->getMessage();
                        return false;
                    }
                    $media_object = $this->loadMediaObjectForCheapestPrice($id_media_object);
                    if ($config['cache']['enabled'] == true && in_array('OBJECT', $config['cache']['types'])) {
                        $media_object->updateCache($id_media_object);
                    }
                    $media_object->createSearchIndex();
                    $this->_indexMediaObject($id_media_object, $media_object->id_object_type);
                } else {
                    // No custom hooks, but time-dependent data (cheapest prices, early-bird expiry,
                    // is_running) must be recalculated on every import run.
                    $media_object = $this->loadMediaObjectForCheapestPrice($id_media_object);
                    $media_object->insertCheapestPrice();
                    if ($config['cache']['enabled'] == true && in_array('OBJECT', $config['cache']['types'])) {
                        $media_object->updateCache($id_media_object);
                    }
                    $media_object->createSearchIndex();
                    $this->_indexMediaObject($id_media_object, $media_object->id_object_type);
                }
                // Throttle: hash-only cycles complete in ~35ms, causing ~30 req/s bursts
                // over a single HTTP/2 connection which can saturate NAT/conntrack limits.
                if ($this->_import_type === 'sync') {
                    usleep(50000);
                }
                return true;
            }

            $this->_start_time = microtime(true);
            try {
            $this->_db->beginTransaction();
            // Serialize writers for this object before InnoDB takes the import's read snapshot.
            // Keep the last successful hash until the import has completed.
            $this->_db->execute(
                'INSERT INTO ' . (new ImportHash())->getDbTableName() . ' (id, scope, hash, updated_at) VALUES (?, ?, ?, NOW()) '
                . 'ON DUPLICATE KEY UPDATE id = id',
                [(string) $id_media_object, 'media_object', '']
            );
            $current_object = new ORM\Object\MediaObject($id_media_object, false, true);
            $disable_touristic_data_import = (isset($config['data']['touristic']['disable_touristic_data_import']) && in_array($response[0]->id_media_objects_data_type, $config['data']['touristic']['disable_touristic_data_import']));
            if (false == $disable_touristic_data_import) {
                MediaObject::deleteTouristic($id_media_object);
            }
            $current_object->delete(true);

            if (!empty($response[0]->insurance_group) && is_a($response[0]->insurance_group, 'stdClass')) {
                $incomingInsuranceIds = [];
                if (!empty($response[0]->insurance_group->insurances)) {
                    foreach ($response[0]->insurance_group->insurances as $ins) {
                        $incomingInsuranceIds[] = $ins->id;
                    }
                }
                $newIds = array_diff($incomingInsuranceIds, self::$_importedInsuranceIds);

                if (!empty($newIds)) {
                    $this->_log[] = Writer::write(
                        $this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): importing insurance data (' . count($incomingInsuranceIds) . ' insurances, ' . count($newIds) . ' new)',
                        Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO
                    );
                    $tmpObject = new \stdClass();
                    $tmpObject->touristic_insurance_groups = !empty($response[0]->insurance_group->insurance_groups) ? $response[0]->insurance_group->insurance_groups : [];
                    $tmpObject->touristic_insurance_to_group = !empty($response[0]->insurance_group->insurance_to_group) ? $response[0]->insurance_group->insurance_to_group : [];
                    $tmpObject->touristic_insurances = !empty($response[0]->insurance_group->insurances) ? $response[0]->insurance_group->insurances : [];
                    $tmpObject->touristic_insurances_to_price_table = !empty($response[0]->insurance_group->insurances_to_price_table) ? $response[0]->insurance_group->insurances_to_price_table : [];
                    $tmpObject->touristic_insurances_price_tables = !empty($response[0]->insurance_group->insurances_price_tables) ? $response[0]->insurance_group->insurances_price_tables : [];
                    $tmpObject->touristic_insurance_to_attribute = !empty($response[0]->insurance_group->insurance_to_attribute) ? $response[0]->insurance_group->insurance_to_attribute : [];
                    $tmpObject->touristic_insurance_attributes = !empty($response[0]->insurance_group->insurance_attributes) ? $response[0]->insurance_group->insurance_attributes : [];
                    $tmpObject->touristic_insurance_to_alternate = !empty($response[0]->insurance_group->alternate_insurance_to_insurance) ? $response[0]->insurance_group->alternate_insurance_to_insurance : [];
                    $tmpObject->touristic_insurance_to_insurance = !empty($response[0]->insurance_group->additional_insurance_to_insurance) ? $response[0]->insurance_group->additional_insurance_to_insurance : [];
                    $tmpObject->touristic_insurance_surcharges = !empty($response[0]->insurance_group->insurance_surcharges) ? $response[0]->insurance_group->insurance_surcharges : [];
                    $touristic_data_importer = new TouristicData();
                    $touristic_data_importer->import($tmpObject, $id_media_object, $this->_import_type);
                    self::$_importedInsuranceIds = array_values(array_unique(array_merge(self::$_importedInsuranceIds, $incomingInsuranceIds)));
                    $this->_log[] = Writer::write(
                        $this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): insurance import done',
                        Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO
                    );
                } else {
                    $this->_log[] = Writer::write(
                        $this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): insurance data already imported, skipping (' . count($incomingInsuranceIds) . ' insurances)',
                        Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO
                    );
                }
            }

            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): parsing data', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
            if (is_a($response[0]->touristic, 'stdClass') && false == $disable_touristic_data_import) {
                $touristic_data_importer = new TouristicData();
                $touristic_data_importer_result = $touristic_data_importer->import($response[0]->touristic, $id_media_object, $this->_import_type);
                $touristic_linked_media_object_ids = $touristic_data_importer_result['linked_media_object_ids'];
                $starting_point_ids = $touristic_data_importer_result['starting_point_ids'];

                foreach ($touristic_data_importer->getLog() as $log) {
                    Writer::write($log, WRITER::OUTPUT_FILE, 'touristic_data_import', WRITER::TYPE_INFO);
                }
                foreach ($touristic_data_importer->getErrors() as $error) {
                    Writer::write($error, WRITER::OUTPUT_FILE, 'touristic_data_import', WRITER::TYPE_ERROR);
                    $this->_errors[] = '[TouristicData] ' . $error;
                }

                if (is_array($starting_point_ids) && count($starting_point_ids) > 0) {
                    $this->_log[] = ' Importer::_importMediaObjectTouristicData(' . $id_media_object . '): importing starting point options';
                    $starting_point_options_importer = new StartingPointOptions($starting_point_ids);
                    $starting_point_options_importer->import();
                }

                if (is_array($touristic_linked_media_object_ids) && count($touristic_linked_media_object_ids) > 0) {
                    $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): found linked media objects in touristic data. Importing ...', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
                    $this->importMediaObjectsFromArray($touristic_linked_media_object_ids, false);
                }
            }

            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): touristic import finished', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);

            if (is_a($response[0]->touristic->touristic_base, 'stdClass') && true == $disable_touristic_data_import) {
                $fake_data = new \stdClass();
                $fake_data->touristic_base = $response[0]->touristic->touristic_base;
                $touristic_data_importer = new TouristicData();
                $touristic_data_importer->import($fake_data, $id_media_object, $this->_import_type);
            }

            $disable_virtual_price_calculation = (isset($config['data']['touristic']['disable_virtual_price_calculation']) && in_array($response[0]->id_media_objects_data_type, $config['data']['touristic']['disable_virtual_price_calculation']));
            if (!empty($response[0]->cheapest_prices) && !$disable_virtual_price_calculation) {
                $touristic_data_importer = new MediaObjectCheapestPrice();
                $touristic_data_importer->import($response[0]->cheapest_prices, $id_media_object, $this->_import_type);
            }

            $disable_manual_cheapest_price_import = (isset($config['data']['touristic']['disable_manual_cheapest_price_import']) && in_array($response[0]->id_media_objects_data_type, $config['data']['touristic']['disable_manual_cheapest_price_import']));
            if (is_array($response[0]->cheapest_prices) && !$disable_manual_cheapest_price_import) {
                $manual_cheapest_price_importer = new ManualCheapestPrice($response[0]->cheapest_prices);
                $manual_cheapest_price_importer->import();
            }

            if (is_array($response[0]->my_contents_to_media_object)) {
                $my_content_importer = new MyContent($response[0]->my_contents_to_media_object);
                $my_content_importer->import();
            }

            if (isset($response[0]->agencies) && is_array($response[0]->agencies) && count($response[0]->agencies) > 0) {
                $agency_importer = new Agency($response[0]->agencies, $id_media_object);
                $agency_importer->import();
                foreach ($agency_importer->getLog() as $log) {
                    Writer::write($log, WRITER::OUTPUT_FILE, 'agency_import', WRITER::TYPE_INFO);
                }
                foreach ($agency_importer->getErrors() as $error) {
                    Writer::write($error, WRITER::OUTPUT_FILE, 'agency_import', WRITER::TYPE_ERROR);
                    $this->_errors[] = '[Agency] ' . $error;
                }
            }

            // Import global data only once per session (Brand, Season, Port, Powerfilter)
            if (!self::$_globalImportsExecuted['brand']) {
                $brands_importer = new Brand();
                $brands_importer->import();
                self::$_globalImportsExecuted['brand'] = true;
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): Brand import executed (once per session)', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
            }

            if (!self::$_globalImportsExecuted['season']) {
                $seasons_importer = new Season();
                $seasons_importer->import();
                self::$_globalImportsExecuted['season'] = true;
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): Season import executed (once per session)', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
            }

            if (!self::$_globalImportsExecuted['port']) {
                $ports_importer = new Port();
                $ports_importer->import();
                self::$_globalImportsExecuted['port'] = true;
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): Port import executed (once per session)', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
            }

            if (!self::$_globalImportsExecuted['powerfilter']) {
                $powerfilter_importer = new Import\Powerfilter();
                $powerfilter_importer->import();
                self::$_globalImportsExecuted['powerfilter'] = true;
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): Powerfilter import executed (once per session)', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
                if (isset($config['data']['search_mongodb']['enabled']) && $config['data']['search_mongodb']['enabled'] === true) {
                    $Indexer = new Search\MongoDB\Indexer();
                    $Indexer->upsertPowerfilter();
                }
            }
            $itinerary_importer = new Itinerary($id_media_object);
            $itinerary_importer->import();

            $media_object_importer = new Import\MediaObject();
            $media_object = $media_object_importer->import($response[0]);

            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): media object imported', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);

            if (false == $disable_touristic_data_import && !self::$_globalImportsExecuted['earlybird']) {
                $early_bird_importer = new EarlyBird();
                $early_bird_importer->import();
                self::$_globalImportsExecuted['earlybird'] = true;
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): EarlyBird import executed (once per session)', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
            }
            if (false == $disable_touristic_data_import) {
                $this->_log[] = ' Importer::importMediaObject(' . $media_object->getId() . '):  Deleting CheapestPriceSpeed entries';
                $this->_db->delete('pmt2core_cheapest_price_speed', ['id_media_object = ?', $media_object->id]);
                $this->_log[] = ' Importer::importMediaObject(' . $media_object->getId() . '):  Inserting CheapestPriceSpeed entries';
            }

            if(false == $disable_touristic_data_import){
                $discount_importer = new MediaObjectDiscount();
                $discount_importer->import($response[0]->discounts, $id_media_object, $this->_import_type);
                MediaObject\ManualDiscount::convertManualDiscountsToEarlyBird($id_media_object);
                $media_object->readRelations(self::READ_RELATIONS_EXCLUDE_FOR_CHEAPEST_PRICE);
                try {
                    $media_object->insertCheapestPrice();
                } catch (Exception $e) {
                    $this->_log[] = ' Importer::importMediaObject(' . $media_object->getId() . '):  Creating cheapest price failed: ' . $e->getMessage();
                    $this->_errors[] = '[CheapestPrice] Importer::importMediaObject(' . $media_object->getId() . '):  Creating cheapest price failed: ' . $e->getMessage();
                }
            }

            if (is_array($response[0]->data)) {
                $media_object_data_importer = new MediaObjectData($response[0], $id_media_object, $this->_import_type, $import_linked_objects);
                $media_object_data_importer_result = $media_object_data_importer->import();

                $linked_media_object_ids = $media_object_data_importer_result['linked_media_object_ids'];
                $category_tree_ids = $media_object_data_importer_result['category_tree_ids'];
                $imported_languages = $media_object_data_importer_result['languages'];

                if(is_array($category_tree_ids) && count($category_tree_ids) > 0) {
                    $this->_imported_category_tree_ids = array_merge($this->_imported_category_tree_ids, $category_tree_ids);
                    $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::_importMediaObjectData(' . $id_media_object . '): Importing Category Trees', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
                    $category_tree_importer = new CategoryTree($category_tree_ids, $this->_import_type === 'fullimport');
                    $category_tree_importer_result = $category_tree_importer->import();
                    if(isset($category_tree_importer_result['linked_media_object_ids'])){
                        $linked_media_object_ids = array_merge($linked_media_object_ids, $category_tree_importer_result['linked_media_object_ids']);
                    }
                }

                if(is_array($linked_media_object_ids) && count($linked_media_object_ids) > 0) {
                    $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): found linked media objects in media object data. Importing ...', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
                    $this->importMediaObjectsFromArray($linked_media_object_ids);
                }

                $primary_ids = $config['data']['primary_media_type_ids'] ?? [];
                $should_build_routes = empty($primary_ids) || $media_object->isAPrimaryType();
                if (is_array($imported_languages) && $should_build_routes) {
                    $this->_log[] = ' Deleting Route entries for media object id: ' . $id_media_object;
                    $this->_db->delete('pmt2core_routes', ['id_media_object = ?', $id_media_object]);
                    $this->_log[] = ' Inserting Route entries for media object id: ' . $id_media_object;
                    $pretty_urls_from_api = isset($response[0]->pretty_urls) && is_array($response[0]->pretty_urls) ? $response[0]->pretty_urls : [];
                    $route_data = [];
                    $route_languages = $media_object->usesPrettyUrlStrategy('pressmind') ? [null] : $imported_languages;
                    foreach ($route_languages as $language) {
                        try {
                            $routes = $media_object->buildPrettyUrlRouteData($language, $pretty_urls_from_api, $imported_languages);
                            foreach ($routes as $route) {
                                if (!empty($route['warning'])) {
                                    $this->_log[] = Writer::write($route['warning'], Writer::OUTPUT_BOTH, 'import', Writer::TYPE_WARNING);
                                }
                                $route_data[] = [
                                    'id_media_object' => $id_media_object,
                                    'id_object_type' => $media_object->id_object_type,
                                    'route' => $route['route'],
                                    'language' => $route['language'],
                                    'title' => $route['title'],
                                    'description' => $route['description'],
                                ];
                            }
                        } catch (Exception $e) {
                            $this->_log[] = ' Creating routes failed for media object id ' . $id_media_object . ': ' . $e->getMessage();
                            $this->_errors[] = '[Routes] Creating routes failed for media object id ' . $id_media_object . ': ' . $e->getMessage();
                        }
                    }
                    if (!empty($route_data)) {
                        $this->_batchInsertRoutes($route_data);
                    }
                    $this->_log[] = ' Routes inserted for media object id: ' . $id_media_object;
                }
            }

            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): media object data imported', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);

            $my_content_importer_has_run = false;

            if(false == $disable_touristic_data_import && isset($config['data']['touristic']['my_content_class_map']) && isset($response[0]->my_contents_to_media_object) && is_array($response[0]->my_contents_to_media_object)) {
                foreach($response[0]->my_contents_to_media_object as $my_content) {
                    if(isset($config['data']['touristic']['my_content_class_map'][$my_content->id_my_content])) {
                        $touristic_class_name = $config['data']['touristic']['my_content_class_map'][$my_content->id_my_content];
                        /** @var ImportInterface $custom_importer */
                        $custom_importer = new $touristic_class_name($my_content, $id_media_object);
                        $custom_importer->import();
                        foreach ($custom_importer->getLog() as $log) {
                            Writer::write($log, WRITER::OUTPUT_FILE, 'my_content_class_map', WRITER::TYPE_INFO);
                        }
                        foreach ($custom_importer->getErrors() as $error) {
                            Writer::write($error, WRITER::OUTPUT_FILE, 'my_content_class_map', WRITER::TYPE_ERROR);
                            $this->_errors[] = '[MyContent] ' . $error;
                        }
                    }
                }
            }

            if(isset($config['data']['media_type_custom_import_hooks'][$response[0]->id_media_objects_data_type]) &&
                is_array($config['data']['media_type_custom_import_hooks'][$response[0]->id_media_objects_data_type]) &&
                $my_content_importer_has_run == false) {
                foreach ($config['data']['media_type_custom_import_hooks'][$response[0]->id_media_objects_data_type] as $custom_import_class_name) {
                    $custom_import_class = new $custom_import_class_name($id_media_object);
                    $custom_import_class->import();
                    foreach ($custom_import_class->getLog() as $log) {
                        Writer::write($log, WRITER::OUTPUT_FILE, 'custom_import_hook', WRITER::TYPE_INFO);
                    }
                    foreach ($custom_import_class->getErrors() as $error) {
                        Writer::write($error, WRITER::OUTPUT_BOTH, 'custom_import_hook', WRITER::TYPE_ERROR);
                        $this->_errors[] = '[CustomImportHook] ' . $error;
                    }
                    if(method_exists($custom_import_class, 'getWarnings')){
                        foreach ($custom_import_class->getWarnings() as $warning) {
                            Writer::write($warning, WRITER::OUTPUT_BOTH, 'custom_import_hook', WRITER::TYPE_WARNING);
                            $this->_errors[] = '[CustomImportHook] ' . $warning;
                        }
                    }
                }
                // reinitialize from DB, never from a stale OBJECT cache snapshot
                $media_object = $this->loadMediaObjectForCheapestPrice($id_media_object);
                $media_object->insertCheapestPrice();
            }

            ImportHash::store((string) $id_media_object, 'media_object', $newHash);
            $this->_changed_ids[] = $id_media_object;
            $this->_db->commit();
            } catch (SchemaMigratedException $e) {
                try { $this->_db->rollback(); } catch (Exception $ignore) {}
                $this->_log[] = Writer::write(
                    'Schema migration completed for MediaObject ' . $id_media_object . ': ' . $e->getMessage(),
                    Writer::OUTPUT_BOTH,
                    'import',
                    Writer::TYPE_INFO
                );
                throw $e;
            } catch (Exception $e) {
                $this->_db->rollback();
                $this->_log[] = Writer::write(
                    'TRANSACTION ROLLBACK for MediaObject ' . $id_media_object . ': ' . $e->getMessage()
                    . "\n" . 'Exception in: ' . $e->getFile() . ':' . $e->getLine()
                    . "\n" . $e->getTraceAsString(),
                    Writer::OUTPUT_BOTH,
                    'import',
                    Writer::TYPE_ERROR
                );
                $this->_errors[] = '[TransactionRollback] TRANSACTION ROLLBACK for MediaObject ' . $id_media_object
                    . ': ' . $e->getMessage();
                return false;
            }

            if($config['cache']['enabled'] == true && in_array('OBJECT', $config['cache']['types'])) {
                $media_object->updateCache($id_media_object);
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '):  Cache has been updated', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
            }

            $this->_indexMediaObjectFromDatabase($id_media_object);

            unset($response);
            unset($media_object);

            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '):  Objects removed from heap', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . '--------------------------------------------------------------------------------', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
            $overall_time_elapsed = number_format(microtime(true) - $this->_overall_start_time, 4) . ' sec';
            $this->_log[] = Writer::write('Total import time: ' . $overall_time_elapsed, Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);

            return ($import_error == false);
        } else {
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObject(' . $id_media_object . '): RestClient-Request for Media Object ID: ' . $id_media_object . ' failed', Writer::OUTPUT_FILE, 'import', Writer::TYPE_ERROR);
            $this->_errors[] = '[RestClient] Importer::importMediaObject(' . $id_media_object . '): RestClient-Request for Media Object ID: ' . $id_media_object . ' failed';
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . '--------------------------------------------------------------------------------', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        }
        return false;
    }

    /**
     * @throws Exception
     */
    public function removeOrphans()
    {
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Finding and removing Orphans', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        if (!$this->_api_import_successful) {
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::removeOrphans(): Skipping orphan removal because API ID retrieval was not successful.', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_ERROR);
            return;
        }
        $conf = $this->_config;
        $allowed_object_types = array_keys($conf['data']['media_types']);
        if(!empty($conf['data']['primary_media_type_ids'])) {
            $allowed_object_types = $conf['data']['primary_media_type_ids'];
        }
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::removeOrphans()', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        try {
            foreach ($allowed_object_types as $allowed_object_type) {
                $allowed_visibilities = $conf['data']['media_types_allowed_visibilities'][$allowed_object_type];
                $allowed_visibilities[] = 60; // the hidden visibility is always allowed
                if(is_array($allowed_visibilities)) {
                    foreach ($allowed_visibilities as $allowed_visibility) {
                        $params = [
                            'id_media_object_type' => $allowed_object_type,
                            'visibility' => $allowed_visibility
                        ];
                        $this->_importIds(0, $params);
                    }
                }
            }
        } catch (Exception $e) {
            $this->_api_import_successful = false;
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::removeOrphans(): API call failed, skipping orphan removal: ' . $e->getMessage(), Writer::OUTPUT_BOTH, 'import', Writer::TYPE_ERROR);
            $this->_errors[] = '[OrphanRemoval] Importer::removeOrphans(): API call failed, skipping orphan removal: ' . $e->getMessage();
            return;
        }
        $pending_ids = Queue::getAllPending();
        foreach ($pending_ids as $id_media_object) {
            Queue::remove($id_media_object);
            $this->_imported_ids[] = $id_media_object;
        }
        if (empty($this->_imported_ids)) {
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::removeOrphans(): Skipping orphan removal because no objects were imported (empty imported list).', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_ERROR);
            return;
        }
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . 'Importer::removeOrphans() Checking ' . count($this->_imported_ids) . ' mediaobjects', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        $this->_findAndRemoveOrphans();
    }

    /**
     * Batch insert routes for better performance
     * @param array $routes Array of route data arrays with keys: id_media_object, id_object_type, route, language, title, description
     */
    private function _batchInsertRoutes($routes)
    {
        if (empty($routes)) {
            return;
        }

        $columns = ['id_media_object', 'id_object_type', 'route', 'language', 'title', 'description'];
        $placeholders = [];
        $values = [];

        foreach ($routes as $route) {
            $placeholders[] = '(?, ?, ?, ?, ?, ?)';
            $values[] = $route['id_media_object'];
            $values[] = $route['id_object_type'];
            $values[] = $route['route'];
            $values[] = $route['language'];
            $values[] = $route['title'] ?? null;
            $values[] = $route['description'] ?? null;
        }

        $query = "INSERT INTO pmt2core_routes (" . implode(', ', $columns) . ") VALUES " . implode(', ', $placeholders);
        $this->_db->execute($query, $values);
    }

    /**
     * @throws Exception
     */
    private function _findAndRemoveOrphans()
    {
        $query = "SELECT id FROM pmt2core_media_objects";
        $config = $this->_config;
        if(!empty($config['data']['primary_media_type_ids'])) {
            $query = "SELECT id FROM pmt2core_media_objects WHERE id_object_type IN (" . implode(',', $config['data']['primary_media_type_ids']) . ")";
        }
        $existing_media_objects = $this->_db->fetchAll($query);
        $total_in_db = count($existing_media_objects);
        // Use hash set for O(1) lookup instead of in_array O(n)
        $imported_ids_set = array_flip($this->_imported_ids);
        $orphan_ids = [];
        foreach($existing_media_objects as $media_object) {
            if(!isset($imported_ids_set[$media_object->id])) {
                $orphan_ids[] = $media_object;
            }
        }
        $orphan_count = count($orphan_ids);
        $max_ratio = isset($config['data']['import']['max_orphan_delete_ratio']) ? floatval($config['data']['import']['max_orphan_delete_ratio']) : 0.5;
        $force_removal = isset($config['data']['import']['force_orphan_removal']) && $config['data']['import']['force_orphan_removal'] === true;
        if ($total_in_db > 0 && $orphan_count > 0 && !$force_removal) {
            $ratio = $orphan_count / $total_in_db;
            if ($ratio > $max_ratio) {
                $this->_log[] = Writer::write(
                    $this->_getElapsedTimeAndHeap() . ' Importer::_findAndRemoveOrphans(): ABORTED - Orphan delete ratio ' . round($ratio * 100, 1) . '% (' . $orphan_count . '/' . $total_in_db . ') exceeds max_orphan_delete_ratio ' . ($max_ratio * 100) . '%. Set data.import.force_orphan_removal to true to override.',
                    Writer::OUTPUT_BOTH,
                    'import',
                    Writer::TYPE_ERROR
                );
                $this->_errors[] = '[OrphanRemoval] Orphan removal aborted: delete ratio ' . round($ratio * 100, 1) . '% exceeds threshold ' . ($max_ratio * 100) . '%';
                return;
            }
        }
        foreach($orphan_ids as $media_object) {
            $media_object_to_remove = new MediaObject($media_object->id);
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Found Orphan: ' . $media_object->id . ' -> deleting ...', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
            try {
                // MediaObject::delete() handles MongoDB index/calendar and MySQL
                $media_object_to_remove->delete(true);
                ImportHash::deleteHash((string) $media_object->id, 'media_object');
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Orphan: ' . $media_object->id . ' deleted', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
            } catch (Exception $e) {
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Deletion of Orphan ' . $media_object->id . ' failed: ' . $e->getMessage(), Writer::OUTPUT_FILE, 'import', Writer::TYPE_ERROR);
                $this->_errors[] = '[OrphanRemoval] Deletion of Orphan ' . $media_object->id . '): failed: ' . $e->getMessage();
            }
        }
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Finding and removing Orphans done', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);

        // Remove orphan attachments (attachments without any MediaObject reference)
        $this->_removeOrphanAttachments();
    }

    /**
     * Build a hash of config sections that affect indexing (MongoDB, OpenSearch, fulltext, calendar).
     * When this hash changes, re-indexing is forced even if data hash is unchanged.
     *
     * @return string SHA256 hash
     */
    private function _getIndexingConfigHash(): string
    {
        $config = $this->_config;
        $sections = [
            'build_for' => $config['data']['search_mongodb']['search']['build_for'] ?? null,
            'categories' => $config['data']['search_mongodb']['search']['categories'] ?? null,
            'custom_order' => $config['data']['search_mongodb']['search']['custom_order'] ?? null,
            'media_types_fulltext_index_fields' => $config['data']['media_types_fulltext_index_fields'] ?? null,
            'search_opensearch' => $config['data']['search_opensearch'] ?? null,
            'occupancies' => $config['data']['touristic']['occupancies'] ?? null,
        ];
        return hash('sha256', json_encode($sections));
    }

    /**
     * Extract linked media object IDs from API response data (objectlink fields only).
     * Used when parent import is skipped due to hash match so linked objects still get hash-checked.
     *
     * @param array $response API response array with [0] = stdClass (single media object)
     * @return array list of linked media object IDs
     */
    private function extractLinkedObjectIds(array $response): array
    {
        $ids = [];
        if (empty($response[0]->data) || !is_array($response[0]->data)) {
            return $ids;
        }
        $config = $this->_config;
        $allowed_media_objects = array_keys($config['data']['media_types'] ?? []);
        foreach ($response[0]->data as $data_field) {
            if (!isset($data_field->type) || $data_field->type !== 'objectlink') {
                continue;
            }
            if (empty($data_field->value) || !is_object($data_field->value) || empty($data_field->value->objects) || !is_array($data_field->value->objects)) {
                continue;
            }
            $id_object_type = $data_field->id_object_type ?? null;
            if ($id_object_type !== null && !in_array($id_object_type, $allowed_media_objects)) {
                continue;
            }
            foreach ($data_field->value->objects as $linked_id) {
                $ids[] = $linked_id;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Removes attachments that are no longer referenced by any MediaObject.
     * This should only run at the end of a full import to avoid deleting
     * attachments that are still being referenced by MediaObjects not yet imported.
     *
     * @throws Exception
     */
    private function _removeOrphanAttachments()
    {
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Finding and removing orphan attachments', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);

        // Find attachments without any reference in AttachmentToMediaObject
        $query = "SELECT a.* FROM pmt2core_attachments a
                  LEFT JOIN pmt2core_attachment_to_media_object rel ON a.id = rel.id_attachment
                  WHERE rel.id IS NULL
                  AND (a.synced_from_file_storage IS NULL OR a.synced_from_file_storage = 0)";

        try {
            $orphanAttachments = $this->_db->fetchAll($query);
        } catch (Exception $e) {
            // Table might not exist yet
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Attachment orphan check skipped (table may not exist): ' . $e->getMessage(), Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
            return;
        }

        $deletedCount = 0;
        foreach ($orphanAttachments as $attachmentData) {
            try {
                $attachment = new Attachment();
                $attachment->read($attachmentData->id);

                // Delete file from storage
                $attachment->deleteFile();

                // Delete database record
                $attachment->delete();

                $deletedCount++;
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Deleted orphan attachment: ' . $attachmentData->id, Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
            } catch (Exception $e) {
                $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Failed to delete orphan attachment ' . $attachmentData->id . ': ' . $e->getMessage(), Writer::OUTPUT_FILE, 'import', Writer::TYPE_ERROR);
            }
        }

        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Removed ' . $deletedCount . ' orphan attachments', Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
    }

    /**
     * @throws Exception
     */
    public function postImport($id_media_object = null)
    {
        $id_media_object = $this->normalizePostImportMediaObjectIds($id_media_object);
        $config = $this->_config;
        if(isset($config['data']['media_type_custom_post_import_hooks']) &&
            is_array($config['data']['media_type_custom_post_import_hooks'])) {
            foreach ($config['data']['media_type_custom_post_import_hooks'] as $id_object_type => $hooks){
                if(!isset($config['data']['media_types'][$id_object_type])){
                    continue;
                }
                foreach ($hooks as $custom_import_class_name) {
                    $custom_import_class = new $custom_import_class_name($id_media_object);
                    $hook_start = microtime(true);
                    $custom_import_class->import($id_media_object);
                    $hook_duration = round(microtime(true) - $hook_start, 4);
                    $count = is_array($id_media_object) ? count($id_media_object) : 1;
                    Writer::write(
                        $this->_getElapsedTimeAndHeap() . ' Importer::postImport(): CustomPostImportHook ' . $custom_import_class_name . ' took ' . $hook_duration . 's for ' . $count . ' object(s)',
                        Writer::OUTPUT_BOTH,
                        'custom_post_import_hook',
                        Writer::TYPE_INFO
                    );
                    foreach ($custom_import_class->getLog() as $log) {
                        Writer::write($log, Writer::OUTPUT_FILE, 'custom_post_import_hook', Writer::TYPE_INFO);
                    }
                    foreach ($custom_import_class->getErrors() as $error) {
                        Writer::write($error, Writer::OUTPUT_FILE, 'custom_post_import_hook', Writer::TYPE_ERROR);
                        $this->_errors[] = '[CustomPostImportHook] ' . $error;
                    }
                    if (method_exists($custom_import_class, 'getWarnings')) {
                        foreach ($custom_import_class->getWarnings() as $warning) {
                            Writer::write($warning, Writer::OUTPUT_FILE, 'custom_post_import_hook', Writer::TYPE_WARNING);
                            $this->_errors[] = '[CustomPostImportHook] ' . $warning;
                        }
                    }
                }
            }
        }
        $safe_ids = implode(',', $id_media_object);
        $image_processor_script = APPLICATION_PATH . '/cli/image_processor.php';
        $image_processor_args = empty($safe_ids) ? '' : ' mediaobject ' . $safe_ids;
        $image_processor_path = $image_processor_script . $image_processor_args;

        $php_binary = isset($config['server']['php_cli_binary']) && !empty($config['server']['php_cli_binary']) ? $config['server']['php_cli_binary'] : 'php';
        if (php_sapi_name() === 'cli') {
            $validation = EnvironmentValidation::validatePhpCliBinary($php_binary);
            if (!$validation['valid']) {
                throw new Exception('Can not run post import scripts: ' . $validation['message']);
            }
            if (!empty($validation['resolvedPath'])) {
                $php_binary = $validation['resolvedPath'];
            }
        }
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::postImport(): Starting post import processes ', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::postImport(): image_processor ' . $image_processor_path, Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        if(!$this->checkRunFile($image_processor_path)) {
            $cmd = sprintf('bash -c %s', escapeshellarg('exec nohup ' . escapeshellarg($php_binary) . ' ' . escapeshellarg($image_processor_script) . $image_processor_args . ' > /dev/null 2>&1 &'));
            exec($cmd);
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::postImport(): '.$cmd, Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        }
        $file_downloader_path = APPLICATION_PATH . '/cli/file_downloader.php';
        if(!$this->checkRunFile($file_downloader_path))
        {
            $cmd = sprintf('bash -c %s', escapeshellarg('exec nohup ' . escapeshellarg($php_binary) . ' ' . escapeshellarg($file_downloader_path) . ' > /dev/null 2>&1 &'));
            exec($cmd);
            $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::postImport(): '.$cmd, Writer::OUTPUT_BOTH, 'import', Writer::TYPE_INFO);
        }

        if (!empty($config['file_storage']['import_enabled']) && php_sapi_name() === 'cli') {
            $attachment_cli = null;
            $candidates = [
                APPLICATION_PATH . '/cli/file_storage_downloader.php',
                APPLICATION_PATH . '/cli/attachment_downloader.php',
            ];
            foreach ($candidates as $candidate) {
                if (is_file($candidate)) {
                    $attachment_cli = $candidate;
                    break;
                }
            }
            if ($attachment_cli !== null && !$this->checkRunFile($attachment_cli)) {
                $cmd = sprintf('bash -c %s', escapeshellarg('exec nohup ' . escapeshellarg($php_binary) . ' ' . escapeshellarg($attachment_cli) . ' > /dev/null 2>&1 &'));
                exec($cmd);
                $this->_log[] = Writer::write(
                    $this->_getElapsedTimeAndHeap() . ' Importer::postImport(): ' . $cmd,
                    Writer::OUTPUT_BOTH,
                    'import',
                    Writer::TYPE_INFO
                );
            }
        }
    }

    private function normalizePostImportMediaObjectIds($id_media_object): array
    {
        if (!is_array($id_media_object)) {
            $id_media_object = [$id_media_object];
        }
        $ids = [];
        foreach ($id_media_object as $id) {
            $id = trim((string)$id);
            if ($id !== '' && ctype_digit($id)) {
                $id = (int)$id;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        return array_values($ids);
    }

    /**
     * Check run command line path in with active PID
     *
     * @param string $path
     *
     * @return bool
     */
    private function checkRunFile($path)
    {
        if(strtolower(PHP_OS) == 'linux') { //ps -C will only work on Linux this way
            $outputPS = array();
            exec('ps -C php -f', $outputPS);

            foreach ($outputPS as $line) {
                if (strpos($line, $path) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param $ids
     * @param bool $drop_tables
     * @throws Exception
     */
    public function importMediaObjectTypes($ids, $drop_tables = false)
    {
        $this->_log[] = Writer::write($this->_getElapsedTimeAndHeap() . ' Importer::importMediaObjectTypes(' . implode(',' ,$ids) . '): Starting import', Writer::OUTPUT_FILE, 'import', Writer::TYPE_INFO);
        $media_object_type_importer = new MediaObjectType($ids);
        $media_object_type_importer->import($drop_tables);
    }

    /**
     * @return array
     */
    public function getLog()
    {
        return $this->_log;
    }

    public function hasErrors()
    {
        return count($this->_errors) > 0;
    }

    public function getErrors()
    {
        return $this->_errors;
    }

    /**
     * Normalizes error detail by removing Importer method prefix with media object ID
     * so that the same error across multiple media objects groups into one line.
     *
     * @param string $detail
     * @return string
     */
    private function _normalizeErrorDetailForGrouping(string $detail): string
    {
        return trim(preg_replace(
            '/^Importer::(_importMediaObjectTouristicData|importMediaObject|importTouristicDataOnly)\(\d+\):\s*/',
            '',
            $detail
        ));
    }

    /**
     * Returns a grouped, deduplicated error summary for CLI output.
     * Same errors are grouped with count. Full messages are shown (no truncation).
     * Limits to 5 unique error messages per category to avoid flooding the console.
     *
     * @return string
     */
    public function getGroupedErrorSummary(): string
    {
        if (empty($this->_errors)) {
            return '';
        }

        $grouped = [];
        foreach ($this->_errors as $error) {
            if (preg_match('/^\[([^\]]+)\]\s*(.+)$/s', $error, $matches)) {
                $category = $matches[1];
                $detail = $matches[2];
            } else {
                $category = 'General';
                $detail = $error;
            }
            $detail = $this->_normalizeErrorDetailForGrouping($detail);
            $grouped[$category][] = $detail;
        }

        $lines = [];
        $lines[] = 'WARNING: Import completed with ' . count($this->_errors) . ' error(s):';
        $lines[] = '';

        $maxUniquePerCategory = 5;
        foreach ($grouped as $category => $errors) {
            $uniqueErrors = array_count_values($errors);
            $lines[] = '  [' . $category . '] (' . count($errors) . ' error(s))';
            $displayed = 0;
            foreach ($uniqueErrors as $msg => $count) {
                if ($displayed >= $maxUniquePerCategory) {
                    $remaining = count($uniqueErrors) - $maxUniquePerCategory;
                    $lines[] = '    ... and ' . $remaining . ' more unique error type(s). See log for details.';
                    break;
                }
                $prefix = $count > 1 ? '    (' . $count . 'x) ' : '    - ';
                $lines[] = $prefix . $msg;
                $displayed++;
            }
            $lines[] = '';
        }
        return implode("\n", $lines);
    }

    /**
     * @return string
     */
    private function _getElapsedTimeAndHeap()
    {
        $text = number_format(microtime(true) - $this->_start_time, 4) . ' sec | Heap: ';
        $text .= bcdiv(memory_get_usage(), (1000 * 1000), 2) . ' MByte';
        return $text;
    }
}
