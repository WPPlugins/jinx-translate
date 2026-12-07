<?php

  namespace Jinx\Translate\Compat;

  use Jinx\Translate\Core\BlockTranslator;
  use Jinx\Translate\Core\Language;
  use Jinx\Translate\Core\LanguageRouter;

  /**
   * WooCommerce compatibility.
   *
   * Translated products are separate posts, but cart, orders and stock always use the original
   * product: added translations are mapped to their original, and originals are displayed with
   * the name and link of the translation in the current language. Variations belong to the
   * original only and are shared by all translations.
   */
  class WooCommerce
  {

    const ORDER_META = '_jinx_language';

    private $emailSwitched = [];

    public function init(): void
    {
      // Catalog sorting/filtering (price, stock) uses the product lookup table: translations share the original's row
      add_action('jinx_translate_post_saved', [$this, 'copyLookupRow'], 10, 2);
      add_action('jinx_translate_translation_synced', [$this, 'copyLookupRow'], 10, 2);
      add_action('woocommerce_update_product', [$this, 'resyncProduct'], 20);
      add_action('admin_init', [$this, 'syncExistingLookupRows']);

      // Stock changes of originals (orders) update the translations, e.g. for "in stock" catalog filters
      add_action('woocommerce_product_set_stock', [$this, 'resyncProduct']);
      add_action('woocommerce_variation_set_stock', [$this, 'resyncProduct']);
      add_action('woocommerce_product_set_stock_status', [$this, 'resyncProduct']);

      // Variations of a translated variable product are the ones of the original
      add_filter('woocommerce_variable_children_args', [$this, 'childrenArgs'], 10, 2);

      // Cart always contains originals
      add_filter('woocommerce_add_to_cart_product_id', [$this, 'toOriginalId']);
      add_filter('woocommerce_store_api_add_to_cart_data', [$this, 'storeApiAddToCart']);

      // …displayed in the current language
      add_filter('woocommerce_product_get_name', [$this, 'productName'], 10, 2);
      add_filter('woocommerce_product_variation_get_name', [$this, 'variationName'], 10, 2);
      add_filter('woocommerce_product_title', [$this, 'variationTitle'], 10, 2);

      // Related, upsell and cross-sell products in the current language
      add_filter('woocommerce_related_products', [$this, 'idsInLanguage']);
      add_filter('woocommerce_product_get_upsell_ids', [$this, 'idsInLanguage']);
      add_filter('woocommerce_product_get_cross_sell_ids', [$this, 'idsInLanguage']);
      add_filter('woocommerce_product_get_children', [$this, 'idsInLanguage']); // grouped products

      // Shop, cart, checkout, … pages per language
      foreach (['shop', 'cart', 'checkout', 'myaccount', 'terms', 'refund_returns'] as $page) {
        add_filter("woocommerce_get_{$page}_page_id", [$this, 'pageId']);
      }
      add_filter('request', [$this, 'translatedShopPage'], 20);

      // Order language and customer emails in that language
      add_action('woocommerce_checkout_create_order', [$this, 'rememberOrderLanguage']);
      add_action('woocommerce_store_api_checkout_update_order_meta', [$this, 'rememberOrderLanguage']);
      add_action('woocommerce_admin_order_data_after_order_details', [$this, 'showOrderLanguage']);
      add_filter('woocommerce_allow_switching_email_locale', [$this, 'allowEmailLocale'], 10, 2);
      add_action('woocommerce_email_sent', [$this, 'restoreEmailLocale'], 10, 3);
      foreach (['customer_processing_order', 'customer_completed_order', 'customer_on_hold_order', 'customer_refunded_order', 'customer_invoice', 'customer_note', 'customer_failed_order', 'customer_cancelled_order'] as $emailId) {
        add_filter("woocommerce_email_recipient_{$emailId}", [$this, 'switchEmailLocale'], 1, 3);
      }
    }

    /**
     * Frontend contexts incl. Store API and wc-ajax; the admin works with the real objects
     */
    private function isFrontend()
    {
      return !is_admin() || wp_doing_ajax() && isset($_REQUEST['wc-ajax']);
    }

    private function isTranslation($postId)
    {
      return (int) get_post_meta($postId, '_jinx_translation_of', true) > 0;
    }

    /**
     * Published version of a post in a language (null if none), cached per request
     */
    private function versionIn($postId, $lang)
    {
      static $cache = [];
      $key = $postId.':'.$lang;
      if (!array_key_exists($key, $cache)) {
        $post = get_post($postId);
        $version = $post ? LanguageRouter::translationFor($post, $lang) : null;
        $cache[$key] = $version && $version->post_status === 'publish' ? $version : null;
      }
      return $cache[$key];
    }

    /* ---------- Products ---------- */

    /**
     * Copy the lookup table row (price, stock, rating, …) of the original to the translation
     */
    public function copyLookupRow($translationId, $sourceId): void
    {
      global $wpdb;
      if (get_post_type($sourceId) !== 'product') {
        return;
      }
      $table = $wpdb->prefix.'wc_product_meta_lookup';
      $columns = array_diff($wpdb->get_col("SHOW COLUMNS FROM $table"), ['product_id']);
      if (!$columns) {
        return;
      }
      $list = '`'.implode('`,`', $columns).'`';
      $wpdb->delete($table, ['product_id' => (int) $translationId]);
      $wpdb->query($wpdb->prepare("INSERT INTO $table (product_id, $list) SELECT %d, $list FROM $table WHERE product_id = %d", $translationId, $sourceId));
    }

    /**
     * One-time: lookup rows for product translations created before this integration
     */
    public function syncExistingLookupRows(): void
    {
      if (get_option('jinx_translate_wc_lookup_synced') === '1') {
        return;
      }
      global $wpdb;
      $rows = $wpdb->get_results("SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_jinx_translation_of' AND p.post_type = 'product'");
      foreach ($rows as $row) {
        $this->copyLookupRow((int) $row->post_id, (int) $row->meta_value);
      }
      update_option('jinx_translate_wc_lookup_synced', '1', false);
    }

    /**
     * @param \WC_Product|int $product
     */
    public function resyncProduct($product): void
    {
      $id = $product instanceof \WC_Product ? ($product->get_parent_id() ?: $product->get_id()) : (int) $product;
      $post = get_post($id);
      if ($post) {
        (new BlockTranslator())->resyncTranslations($post->ID, $post);
      }
    }

    public function childrenArgs($args, $product)
    {
      $source = BlockTranslator::getSourcePost($product->get_id());
      if ($source && $source->ID !== $product->get_id()) {
        $args['post_parent'] = $source->ID;
      }
      return $args;
    }

    public function toOriginalId($productId)
    {
      $source = BlockTranslator::getSourcePost((int) $productId);
      return $source ? $source->ID : $productId;
    }

    public function storeApiAddToCart($data)
    {
      if (!empty($data['id'])) {
        $data['id'] = $this->toOriginalId($data['id']);
      }
      return $data;
    }

    public function productName($name, $product)
    {
      if (!$this->isFrontend()) {
        return $name;
      }
      $lang = Language::current();
      if (Language::ofPost($product->get_id()) === $lang) {
        return $name;
      }
      $version = $this->versionIn($product->get_id(), $lang);
      return $version ? get_the_title($version) : $name;
    }

    /**
     * Variation names contain the parent name ("Shirt - Blau"): use the translated parent name
     */
    public function variationName($name, $variation)
    {
      if (!$this->isFrontend()) {
        return $name;
      }
      $parentId = $variation->get_parent_id();
      $lang = Language::current();
      if (!$parentId || Language::ofPost($parentId) === $lang) {
        return $name;
      }
      $version = $this->versionIn($parentId, $lang);
      if (!$version) {
        return $name;
      }
      $original = get_post_field('post_title', $parentId);
      return $original !== '' && strpos($name, $original) === 0 ? get_the_title($version).substr($name, strlen($original)) : $name;
    }

    /**
     * Title of variations is the parent title (used e.g. by the Store API / cart blocks)
     */
    public function variationTitle($title, $product)
    {
      if (!$this->isFrontend() || !$product instanceof \WC_Product_Variation) {
        return $title;
      }
      $version = $this->versionIn($product->get_parent_id(), Language::current());
      return $version && Language::ofPost($product->get_parent_id()) !== Language::current() ? get_the_title($version) : $title;
    }

    /**
     * Replace products by their version in the current language, drop other-language duplicates
     */
    public function idsInLanguage($ids)
    {
      if (!$this->isFrontend() || !is_array($ids)) {
        return $ids;
      }
      $lang = Language::current();
      $result = [];
      foreach ($ids as $id) {
        $source = BlockTranslator::getSourcePost((int) $id);
        if (!$source) {
          continue;
        }
        $version = $this->versionIn($source->ID, $lang);
        $result[] = $version ? $version->ID : $source->ID;
      }
      return array_values(array_unique($result));
    }

    /* ---------- WooCommerce pages ---------- */

    public function pageId($pageId)
    {
      if (!$pageId || !$this->isFrontend() || !Language::requested()) {
        return $pageId;
      }
      $version = $this->versionIn((int) $pageId, Language::current());
      return $version ? $version->ID : $pageId;
    }

    /**
     * A translated shop page with its own slug (/en/store/) shows the product archive
     */
    public function translatedShopPage($queryVars)
    {
      $pageId = (int) ($queryVars['page_id'] ?? 0);
      if (!$pageId || is_admin()) {
        return $queryVars;
      }
      $shop = (int) get_option('woocommerce_shop_page_id');
      if ($shop && $pageId !== $shop && BlockTranslator::getSourcePost($pageId)->ID === $shop) {
        $result = ['post_type' => 'product'];
        if (!empty($queryVars['paged'])) {
          $result['paged'] = $queryVars['paged'];
        }
        return $result;
      }
      return $queryVars;
    }

    /* ---------- Orders and emails ---------- */

    public function rememberOrderLanguage($order): void
    {
      if ($this->isFrontend()) {
        $order->update_meta_data(self::ORDER_META, Language::current());
      }
    }

    public function showOrderLanguage($order): void
    {
      $lang = $order->get_meta(self::ORDER_META);
      $term = $lang ? Language::get($lang) : null;
      if ($term) {
        printf(
          '<p class="form-field form-field-wide"><strong>%s</strong> %s %s</p>',
          esc_html__('Sprache:', 'jinx-translate'),
          Language::flagHtml($term), // phpcs:ignore WordPress.Security.EscapeOutput -- escaped markup
          esc_html($term->name)
        );
      }
    }

    /**
     * WooCommerce switches customer emails to the site language; ours is applied once the order is known
     */
    public function allowEmailLocale($allow, $email)
    {
      return $email->is_customer_email() ? false : $allow;
    }

    public function switchEmailLocale($recipient, $object, $email)
    {
      if (!$object instanceof \WC_Order || isset($this->emailSwitched[spl_object_id($email)])) {
        return $recipient;
      }
      $lang = $object->get_meta(self::ORDER_META) ?: Language::base();
      $locale = \Jinx\Translate\Core\FrontendLanguage::availableLocale(Language::locale($lang));
      if ($locale && switch_to_locale($locale)) {
        $this->emailSwitched[spl_object_id($email)] = true;
        WC()->load_plugin_textdomain();
      }
      return $recipient;
    }

    public function restoreEmailLocale($sent, $emailId, $email): void
    {
      if (isset($this->emailSwitched[spl_object_id($email)])) {
        unset($this->emailSwitched[spl_object_id($email)]);
        restore_previous_locale();
      }
    }
  }
