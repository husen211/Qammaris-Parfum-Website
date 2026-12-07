# Wilayah kelurahan reference table (ORD-30)

The checkout destination search reads `wilayah_kelurahan` (about 84k desa/kelurahan, [ADR-064](../architecture/decisions/ADR-064-kelurahan-reference-and-google-place-search.md)). The rows come from the committed `database/data/wilayah_kelurahan.tsv.gz` and are loaded by migration `2026_12_07_100000_create_wilayah_kelurahan_table`, so the normal deploy step `php artisan migrate --force` fills the table.

## Check after a deploy

On the server, in the release directory:

```bash
php artisan tinker --execute="echo DB::table('wilayah_kelurahan')->count();"
```

The count should equal the number of rows in the data file (83,762 for the file committed with ORD-30). A count of 0, or a lower count, means the load stopped before the end.

## When the load stopped halfway

MySQL commits `CREATE TABLE` at once. If the load in the migration fails (memory, timeout), the table exists but the migration is not recorded. The migration creates the table only when it is missing, and the load commits in chunks of 500 rows and upserts on `kode`, so either of these finishes the job without touching existing rows:

```bash
php artisan migrate --force
# or, when the migration is already recorded but the count is short:
php artisan qammaris:wilayah-import
```

`qammaris:wilayah-import` prints the rows read from the file and the rows now in the table. Run the count check again afterwards. The import never deletes rows; a refreshed data file is loaded the same way.
