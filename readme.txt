=== Square Sync for WooCommerce | Comprehensive Data Sync Between Square and WooCommerce ===
Contributors: pixeldevsau, squarewoosync
Tags: square,inventory sync,woocommerce,woocommerce square,square import
Requires at least: 5.4
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 4.0.0
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Easily Sync your WooCommerce and Square data in real-time with SquareSync for Woo.

== Description ==
**Square Sync for Woocommerce** serves as your comprehensive tool for managing inventory, orders, and transactions between your WooCommerce and Square setups. This plugin is designed to streamline your operations, enhance efficiency, and ensure your sales channels are perfectly aligned. With features aimed at simplicity and real-time updates for PRO users, it guarantees a seamless and accurate shopping experience for your customers.


https://www.youtube.com/watch?v=Ja_6UBHnDXk

## Key Features:

- **Smart Import from Square:** Simplify your inventory management by easily importing products from Square into WooCommerce.

- **One-Click Sync:**  With just a single click, synchronize your WooCommerce and Square inventories, orders, and transactions.

- **Woocommerce to Square:** Maintain a sync of your WooCommerce product data, including orders and transactions, with Square.

- **Dynamic Data Control:** Selectively sync product details such as pricing, stock levels, and descriptions.

- **User-Friendly Interface:** Designed for ease of use, requiring no technical expertise.

- **Comprehensive Order and Transaction Syncing:** Ensure your financial records are accurate and up-to-date by automatically syncing orders and transactions between WooCommerce and Square.


## Documentation: 
For more information on installation and setup visit our [Documentation](https://squaresyncforwoo.com/documentation/)


## SquareSync for Woocommerce PRO Features:

- **Real-Time Data Updates:** Keep your product data, orders, and transactions aligned in real-time to prevent overselling and discrepancies.

- **Update Scheduler:** Keep your data updated on a re-occuring interval. Choose your data, your update frequency, your primary source and let SquareSync for Woocommerce handle the rest.

- **Product Matcher:** Match your existing Woocommerce Products to Square Items for syncing purposes.

- **Auto Product Creator:** Automatically create Square Items when you create Woocommerce Products

- **Support for Product Variations:** Import images without duplicates, maintaining a clean and organized product catalog.

- **Advanced Image Import:** Easily enhance your product catalog with our image import feature. No duplicate images.

- **Export to Square:** Export existing Woocommerce products to Square, perfect for existing Woocommerce Stores.

- **Hierarchical Category Import:**  Effortlessly organize your products by mirroring your Square inventory structure on your WooCommerce site.

- **Customers:**  Import, Export and link your existing Square customers to WooCommerce. Map Square Groups to WordPress roles and more


- **Dedicated Customer Support:** Our support team is always ready to assist you with any questions or issues, ensuring a smooth and hassle-free experience.

- **Square Loyalty Program (Coming Soon):** Enable customers to earn and redeem points seamlessly across purchases.


Learn more at [squaresyncforwoo.com](https://squaresyncforwoo.com/)


## Why SquareSync for Woocommerce?

- **Boost Productivity:** By automating the inventory syncing process, SquareSync for Woocommerce frees up your time, allowing you to focus on growing your business rather than managing backend operations.

- **Enhance Accuracy:** Reduce human error with automated updates, ensuring your inventory levels are always precise across your online and physical stores.

- **Improve Customer Satisfaction:** With accurate inventory levels, your customers will enjoy a better shopping experience, leading to higher satisfaction and repeat business.


SquareSync for Woocommerce is the ultimate tool for small business owners aiming to enhance their online presence and operational efficiency. It simplifies product management, saving time and minimizing errors. By supporting your business's growth and improving service quality, SquareSync for Woocommerce helps you stand out in a competitive market.

## As mentioned in
- [WooCommerce Inventory Management Software | Wptowp](https://wptowp.com/blog/woocommerce-inventory-management-squaresync/)
- [SquareSync for Woo review by WP Mayor](https://wpmayor.com/squaresync-for-woo-review/)


== Installation ==

1. Download the SquareSync for Woocommerce plugin from the WordPress repository.
2. Upload the plugin to your WordPress site under /wp-content/plugins/ directory.
3. Navigate to the 'Plugins' menu in WordPress to activate SquareSync for Woocommerce.
4. Access the SquareSync for Woocommerce settings from your admin dashboard to configure the plugin according to your needs.

== 3rd Party Services ==
Our plugin seamlessly integrates with [Square](https://squareup.com), a comprehensive payment processing and inventory management platform. This plugin utilizes the Square API to bridge the gap bewteen Woocommerce and Square Inventory, specifically through the endpoint: https://connect.squareup.com/v2. This integration is essential for the plugin to work. 

Square's Terms of Service: [View Terms](https://squareup.com/au/en/legal/general/ua)
Square's Privacy Policy: [View Policy](https://squareup.com/au/en/legal/general/privacy)



== Frequently Asked Questions ==

= Can I choose specific data to sync between Square and WooCommerce? =
Yes, our Dynamic Data Import feature allows you to select exactly which data points you want to synchronize, such as pricing, stock levels, and product descriptions.

= How does the real-time syncing work? (PRO ONLY) =
Only our [SquareSync for Woocommerce PRO](https://squaresyncforwoo.com/) plugin supports real-time syncing. Real-time syncing in our PRO version ensures that inventory, orders, and transaction changes in Square are immediately reflected in WooCommerce and vice versa.

= Can I manually sync data? =
Yes! You can manually sync data between Square and WooCommerce and vice versa. Choose from all data fields or select a few; it's up to you!

= Will this plugin work with product variations? (PRO ONLY) =
Our pro version of the plugin supports various product variations, so you can manage complex inventories with ease.

= Can I import images and categories? (PRO ONLY) =
Only our [SquareSync for Woocommerce PRO](https://squaresyncforwoo.com/) plugin includes a smart image import feature that ensures no duplicate images are imported, streamlining your visual management. Additionally, it supports the import of categories, maintaining hierarchical structures for efficient organization and navigation.

= What kind of customer support do you offer?  =
We provide dedicated customer support for any questions or issues you may encounter. Our team is committed to helping you make the most out of our plugin.

== Screenshots ==

1-Dashboard
2-Square Inventory Import
3-Dynamic Data Import
4-Order and Transaction Sync

== Changelog ==
= 4.0.0 =
* Improvements in retreiving Square products
* Customers Dashboard Implementation
* Toggle switch to only show products from set location

= 3.0.3 =
* Tested up to WordPress version 6.6 

= 3.0.2 = 
* Fix issue with syncing when variation has no unique sku

= 3.0.1 = 
* Support for multiple inventory states
* Fix location id bug

= 3.0.0 = 
* Dashboard design overhaul
* Use cron to fetch inventory
* Settings page overhaul
* Improved product import and export

= 2.0.16 = 
* Orders - Fix guest customer syncing

= 2.0.15 = 
* Update plugin dependancies

= 2.0.14 = 
* Payments API - fixing locations data

= 2.0.13 = 
* Tested updated 6.5.2
* Update readme for new Pro Features

= 2.0.12 = 
* HOTFIX: Orders sync - incorrect location id

= 2.0.11 = 
* HOTFIX: woo to square sync

= 2.0.10 = 
* Update website urls

= 2.0.9 =
* Add blueprint.json
* Update readme for new plugin name

= 2.0.8 =
* Update author

= 2.0.7 =
* Changed plugin ownership

= 2.0.6 =
* Remove phone numbers from Order sync due to Square limitation on international phone numbers

= 2.0.4 =
* Orders hot fix - remove null values

= 2.0.3 =
* Increased orders collected per page
* Update orders table ui to update state without reloading
* Enhanced error logging
* Square Customer creation hot fix

= 2.0.2 =
* Woocommerce get orders, customer id null case

= 2.0.1 =
* Orders hotfix

= 2.0.0 =
* New Major Release: Sync Orders, Transactions and Customers with Square

= 1.5.1 =
* CSS hotfix

= 1.5.0 =
* Added Square Location Selector for inventory counts

= 1.4.2 =
* Initial release on wordpress repository


== Upgrade Notice ==
= 1.4.2 =
Initial release. Please see the description for the full list of features.