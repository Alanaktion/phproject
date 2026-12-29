<?php

abstract class Model extends \DB\SQL\Mapper
{
    /** @var array<string,array> */
    protected $fields = [];
    /** @var string */
    protected $_table_name;

    protected static $requiredFields = [];

    public function __construct($table_name = null)
    {
        $f3 = \Base::instance();

        if (! isset($this->_table_name)) {
            if (empty($table_name)) {
                $f3->error(500, "Model instance does not have a table name specified.");
            } else {
                $this->_table_name = $table_name;
            }
        }

        parent::__construct($f3->get("db.instance"), $this->_table_name, null, $f3->get("cache_expire.db"));
    }

    /**
     * Create and save a new item
     * @return static
     */
    public static function create(array $data)
    {
        $item = new static();

        // Check required fields
        foreach (static::$requiredFields as $field) {
            if (!isset($data[$field])) {
                throw new Exception("Required field {$field} not specified.");
            }
        }

        // Set field values
        foreach ($data as $key => $val) {
            if ($item->exists($key)) {
                if (empty($val) && ($val != 0 || $val === '')) {
                    $val = null;
                }

                $item->set($key, $val);
            }
        }

        // Set auto values if they exist
        if ($item->exists("created_date") && !isset($data["created_date"])) {
            $item->set("created_date", date("Y-m-d H:i:s"));
        }

        $item->save();
        return $item;
    }

    /**
     * Save model, triggering plugin hooks and setting created_date
     * @return mixed
     */
    public function save()
    {
        // Ensure created_date is set if possible
        if (!$this->query && array_key_exists("created_date", $this->fields) && !$this->get("created_date")) {
            $this->set("created_date", date("Y-m-d H:i:s"));
        }

        // Call before_save hooks
        $hookName = str_replace("\\", "/", strtolower(static::class));
        \Helper\Plugin::instance()->callHook("model.before_save", $this);
        \Helper\Plugin::instance()->callHook($hookName . ".before_save", $this);

        // Save object
        $result = parent::save();

        // Call after save hooks
        \Helper\Plugin::instance()->callHook("model.after_save", $this);
        \Helper\Plugin::instance()->callHook($hookName . ".after_save", $this);

        return $result;
    }

    /**
     * Safely delete object if possible, if not, erase the record.
     * @return mixed
     */
    public function delete()
    {
        if (array_key_exists("deleted_date", $this->fields)) {
            $this->set("deleted_date", date("Y-m-d H:i:s"));
            return $this->save();
        }

        return $this->erase();
    }

    /**
     * Build query string and arguments, refusing arrays as bound values.
     * The mapper reads a nested array as the full argument list or as a
     * [value, PDO type] pair, so request input could change how it is bound.
     * @param  string       $fields
     * @param  string|array $filter
     * @return array
     */
    public function stringify($fields, $filter = null, ?array $options = null)
    {
        if (is_array($filter)) {
            foreach (array_slice($filter, 1) as $value) {
                if (is_array($value)) {
                    throw new InvalidArgumentException("Filter values must not be arrays.");
                }
            }
        }

        return parent::stringify($fields, $filter, $options);
    }

    /**
     * Load by ID directly if a string is passed
     * @param  int|array  $filter
     * @param  int        $ttl
     * @return mixed
     */
    public function load($filter = null, ?array $options = null, $ttl = 0)
    {
        if (is_numeric($filter)) {
            return parent::load(["id = ?", $filter], $options, $ttl);
        }

        if (is_array($filter)) {
            return parent::load($filter, $options, $ttl);
        }

        throw new Exception("\$filter must be either int or array.");
    }

    /**
     * Load by an untrusted (request-supplied) ID. Non-numeric values,
     * including arrays, load nothing instead of becoming a raw WHERE clause.
     * @param  mixed $id
     * @return mixed
     */
    public function loadId($id, $ttl = 0)
    {
        if (is_scalar($id) && is_numeric($id)) {
            return parent::load(["id = ?", $id], null, $ttl);
        }
        $this->reset();
        return false;
    }

    /**
     * Takes two dates and creates an inclusive array of the dates between
     * the from and to dates in YYYY-MM-DD format.
     */
    protected function _createDateRangeArray(string $dateFrom, string $dateTo): array
    {
        $range = [];

        $from = strtotime($dateFrom);
        $to = strtotime($dateTo);

        if ($to >= $from) {
            $range[] = date('Y-m-d', $from); // first entry
            while ($from < $to) {
                $from += 86400; // add 24 hours
                $range[] = date('Y-m-d', $from);
            }
        }

        return $range;
    }

    /**
     * Get most recent value of field
     * @return mixed
     */
    protected function _getPrev(string $key)
    {
        if (!$this->query) {
            return null;
        }

        $prev_fields = $this->query[count($this->query) - 1]->fields;
        return array_key_exists($key, $prev_fields) ? $prev_fields[$key]["value"] : null;
    }
}
