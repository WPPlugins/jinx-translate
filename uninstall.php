<?php

  /**
   * Removes the plugin data when Jinx Translate is deleted.
   *
   * Translations are regular posts and stay, as do languages and term translations,
   * so content is not lost by deleting the plugin. Settings and the string tables are removed.
   */

  if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
  }

  function jinx_translate_uninstall_site(): void
  {
    global $wpdb;

    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}jinx_string_translations, {$wpdb->prefix}jinx_strings");

    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'jinx\\_translate\\_%' OR option_name LIKE '\\_transient\\_jinx\\_strings\\_%' OR option_name LIKE '\\_transient\\_timeout\\_jinx\\_strings\\_%'");
    delete_option('jinx_domain_languages');
  }

  if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $blogId) {
      switch_to_blog($blogId);
      jinx_translate_uninstall_site();
      restore_current_blog();
    }
  } else {
    jinx_translate_uninstall_site();
  }
