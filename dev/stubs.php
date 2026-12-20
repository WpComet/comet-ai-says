<?php
/**
 * IDE Stubs for WooCommerce & Optional Classes.
 *
 * This file is NEVER executed or included in runtime. It exists purely
 * to provide symbol signatures for language servers (like Intelephense / PhpStorm)
 * so they do not flag "unknown function" or "unknown class" warnings when
 * the plugin is opened in a standalone workspace.
 */

namespace {
    class WC_Product
    {
        public function get_id(): int { return 0; }
        public function get_name(): string { return ''; }
        public function get_short_description(): string { return ''; }
        public function get_attributes(): array { return []; }
        public function get_type(): string { return 'simple'; }
        public function get_sku(): string { return ''; }
        public function get_price(): string { return ''; }
        public function get_regular_price(): string { return ''; }
        public function get_sale_price(): string { return ''; }
        public function is_on_sale(): bool { return false; }
        public function is_in_stock(): bool { return true; }
    }

    class WC_Product_Attribute
    {
        public function is_taxonomy(): bool { return false; }
        public function get_name(): string { return ''; }
        public function get_options(): array { return []; }
    }

    if (!function_exists('wc_get_product')) {
        function wc_get_product($the_product = false, $args = []): ?WC_Product
        {
            return new WC_Product();
        }
    }

    if (!function_exists('wc_attribute_label')) {
        function wc_attribute_label(string $name, $product = ''): string
        {
            return $name;
        }
    }
}
