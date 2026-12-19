# Example profile

Copy `demo-data-profile.php` to your application's configured profile path and adapt it.

The example assumes:

- `App\Models\Category` has a `name` column and a Laravel factory.
- `App\Models\Product` has `name`, `description`, and `sale_price` columns, a factory, and a `category()` belongs-to relationship.
- Both models use the same database connection.

These are illustrative assumptions, not package defaults. Run discovery and profile validation in your own application before generating records.
