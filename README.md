# Embargo Sync

## Motivation 

Islandora_workbench is great for bulk managing node fields.  I would like to manage embargoes using islandora_workbench.  However, Embargo module field are not node fields.  So, I want to solve this by making matching fields across these two objects, with a way to keep them in sync.

A user will continue to use islandora_workbench to update node fields, and they will also use the Embargo GUI to update embargo fields.  To keep the fields in sync, 'embargo_sync' will update the opposite on revision.

There is also a drush command to sync all items in either direction.

## Description

Keeps **node embargo fields** and **Embargo entities** in sync in both directions, so an embargo can be
managed from either place:

- from [Islandora Workbench](https://github.com/mjordan/islandora_workbench) CSV columns (Workbench cannot write Embargo entities), and
- from the Embargo admin UI (`/admin/content/embargo`).

Whichever side changes last wins; the other side is updated to match.

## Requirements

- Drupal 10 or 11
- [Embargo](https://github.com/discoverygarden/embargo) (tested with 1.8) and the Islandora base module (2.x)
- A node content type to hold the fields. The field instances are shipped as *optional* config for the
  `islandora_object` content type; on a site without it the module still installs (you add the fields to your own bundle).

## Install

```
composer config repositories.embargo_sync vcs https://github.com/uncw-library/embargo_sync
composer require uncw-library/embargo_sync:^1.0
drush en embargo_sync
drush embargo-sync:pull   # optional: backfill node fields from existing embargoes
```

## Node fields

| Field | Values |
|---|---|
| `field_embargo_type` | `files` or `node`. **Empty means no embargo.** |
| `field_embargo_expiration_type` | `indefinite` or `scheduled` |
| `field_embargo_expiration_date` | `YYYY-MM-DD` (used when scheduled) |
| `field_embargo_exempt_ips` | Label of an existing *Embargo IP range* (e.g. `on-campus`) |
| `field_embargo_exempt_users` | Usernames (multiple) |
| `field_embargo_emails` | Contact emails (multiple) |

The IP range label and usernames are plain text so Workbench can write them (Workbench cannot reference
non-taxonomy/node entities). They are resolved to entity IDs on save; unknown values are logged and ignored.
The fields are not on the node edit form by default - add them in *Manage form display* if you want them there.

## Workbench example

```
id,title,field_model,field_embargo_type,field_embargo_expiration_type,field_embargo_expiration_date,field_embargo_exempt_ips,file
item-1,Restricted thesis,Digital Document,files,indefinite,,on-campus,files/thesis.pdf
item-2,Embargoed thesis,Digital Document,files,scheduled,2099-01-01,,files/other.pdf
item-3,Open thesis,Digital Document,,,,,files/open.pdf
```

Use an `update` task to change an embargo; clear the three embargo cells to lift it.

## Behavior and limits

- One embargo per node is managed - the one with the lowest ID. Other embargoes on the node are left alone.
- A write happens only when values differ, and a re-entrancy flag stops the two directions looping.
- Clearing the node fields on a save deletes the embargo. Empty fields on a node that already had none do **not**
  delete an embargo made in the admin UI.
- Deleting a node deletes its embargoes (the Embargo module leaves them orphaned).
- IP range definitions (label, ranges, proxy) are **not** synced; create them in the Embargo admin UI.

## Drush

- `drush embargo-sync:pull` (`esp`) - copy every Embargo entity into its node fields (backfill after installing).
- `drush embargo-sync:push` (`esu`) - create/update Embargo entities from node fields for every node that has them.

## Tests

Kernel tests live in `tests/src/Kernel`. Run them in a Drupal site that has Embargo and Islandora installed and
`phpunit` available, e.g.:

```
vendor/bin/phpunit -c web/core web/modules/custom/embargo_sync/tests
```

## License

MIT. See `LICENSE`.
