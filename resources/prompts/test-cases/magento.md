About Magento 2:
- The entry points are storefront and admin pages (`http`), REST, SOAP and GraphQL APIs, cron jobs and message queue consumers. Evidence steps also go through plugins, observers, DI preferences and layout files.
- Customers buy through the storefront; admin users manage the catalogue, orders and configuration in the admin panel. What a test often needs and the report doesn't say is a product type, a configuration value, a store view or a customer group.
- Edge cases include zero or very large quantities, another store view or currency, and a guest instead of a logged-in customer.
- The REST and SOAP endpoints of one service run the same code and can share test cases.
- An `untraced_view_file` is often a template that a CMS widget places on a page.
- Checkout, prices, totals, stock and orders are `high` priority.
