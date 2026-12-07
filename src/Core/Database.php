<?php

  namespace Jinx\Translate\Core;

  class Database
  {

    public function init(): void
    {
      // Also in the frontend: a site of a network may be visited before its admin
      add_action('init', [$this, 'maybeCreateTables'], 1);

      // Multisite: new sites get their tables right away, deleted sites lose them
      add_action('wp_initialize_site', [$this, 'initializeSite'], 20);
      add_filter('wpmu_drop_tables', [$this, 'dropTables']);
    }

    public static function tables()
    {
      global $wpdb;
      return [$wpdb->prefix.'jinx_strings', $wpdb->prefix.'jinx_string_translations'];
    }

    public function initializeSite($site): void
    {
      switch_to_blog($site->blog_id);
      $this->maybeCreateTables();
      restore_current_blog();
    }

    public function dropTables($tables)
    {
      return array_merge($tables, self::tables());
    }

    /**
     * Activation, for every site when network activated
     */
    public static function activate($networkWide): void
    {
      $db = new self();
      if (is_multisite() && $networkWide) {
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $blogId) {
          switch_to_blog($blogId);
          $db->maybeCreateTables();
          restore_current_blog();
        }
        return;
      }
      $db->maybeCreateTables();
    }

    const VERSION = '3';

    public function maybeCreateTables(): void
    {
      if (get_option('jinx_translate_db_version') !== self::VERSION) {
        $this->createTables();
        $this->repairScannedDomains();
        update_option('jinx_translate_db_version', self::VERSION);
      }
    }

    /**
     * The scanner before 1.1 stored `_x()` calls with context and domain merged into the domain
     * column ("Button text', 'twentytwentyfive"). Split them again and merge duplicates.
     */
    public function repairScannedDomains(): void
    {
      global $wpdb;
      $tableStrings = $wpdb->prefix.'jinx_strings';
      $tableTranslations = $wpdb->prefix.'jinx_string_translations';

      $broken = $wpdb->get_results("SELECT * FROM $tableStrings WHERE domain LIKE '%'', ''%'");
      foreach ($broken as $row) {
        $position = strrpos($row->domain, "', '");
        $context = $row->context !== '' ? $row->context : substr($row->domain, 0, $position);
        $domain = substr($row->domain, $position + 4);

        $existing = $wpdb->get_var($wpdb->prepare(
          "SELECT id FROM $tableStrings WHERE original_value = %s AND context = %s AND domain = %s",
          $row->original_value,
          $context,
          $domain
        ));

        if (!$existing) {
          $wpdb->update($tableStrings, ['domain' => $domain, 'context' => $context], ['id' => $row->id]);
          continue;
        }

        // Keep translations of the duplicate where the correct row has none
        $wpdb->query($wpdb->prepare(
          "UPDATE $tableTranslations t
				SET t.string_id = %d
				WHERE t.string_id = %d AND t.language NOT IN ( SELECT language FROM ( SELECT language FROM $tableTranslations WHERE string_id = %d ) AS x )",
          $existing,
          $row->id,
          $existing
        ));
        $wpdb->delete($tableTranslations, ['string_id' => $row->id]);
        $wpdb->delete($tableStrings, ['id' => $row->id]);
      }

      if ($broken) {
        StringTranslator::flushCache();
      }
    }

    public function createTables(): void
    {
      global $wpdb;

      $charsetCollate = $wpdb->get_charset_collate();

      require_once ABSPATH.'wp-admin/includes/upgrade.php';

      // Table for registered strings
      $tableStrings = $wpdb->prefix.'jinx_strings';
      $sqlStrings = "CREATE TABLE $tableStrings (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			domain varchar(255) NOT NULL DEFAULT '',
			name text NOT NULL,
			original_value text NOT NULL,
			context varchar(255) DEFAULT '',
			PRIMARY KEY  (id),
			KEY domain (domain)
		) $charsetCollate;";

      // Table for translations
      $tableTranslations = $wpdb->prefix.'jinx_string_translations';
      $sqlTranslations = "CREATE TABLE $tableTranslations (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			string_id bigint(20) unsigned NOT NULL,
			language varchar(10) NOT NULL,
			translated_value text NOT NULL,
			PRIMARY KEY  (id),
			KEY string_id (string_id),
			KEY language (language)
		) $charsetCollate;";

      dbDelta($sqlStrings);
      dbDelta($sqlTranslations);
    }
  }
