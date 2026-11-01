<?php
defined('ABSPATH') || exit;
//phpcs:disable WordPress.WP.I18n.TextDomainMismatch
?>
<table class="yeepdf-table yeepdf-woocommerce-table" cellspacing="0">
    <thead>
        <tr>
            <th class="product-name"><?php esc_html_e('Product', 'woocommerce'); ?></th>
            <th class="product-price"><?php esc_html_e('Price', 'woocommerce'); ?></th>
            <th class="product-quantity"><?php esc_html_e('Quantity', 'woocommerce'); ?></th>
            <th class="product-subtotal"><?php esc_html_e('Subtotal', 'woocommerce'); ?></th>
        </tr>
    </thead>
    <tbody>
        <tr>
            <td>
                YeePDF Product
            </td>
            <td>
                $100.00
            </td>
            <td>
                2
            </td>
            <td>
                $200.00
            </td>
        </tr>
    </tbody>
</table>
<?php //phpcs:enable WordPress.WP.I18n.TextDomainMismatch 
?>