# Afaq Todos migration — working stage notes

## Source of truth
- Original source archive: `my.hmasnavi.ir(1).zip`
- Original SQL snapshot: `hmasnavi_my(1).sql`
- Working copy: `/mnt/data/afaq_working`
- The uploaded ZIP and its extracted original were not modified.

## Files changed in this stage
- `todos.php`
- `app/Modules/Todos/TodosRepository.php` (new)
- `app/Modules/Todos/TodosService.php` (new)
- `tests/todos_service_test.php` (new)

## Scope
- Moved task create/update/toggle/soft-delete/restore/permanent-delete and bulk operations out of the page into Repository/Service.
- Moved category list/create/update/delete into Repository/Service.
- Moved task statistics, filtered/sorted task listing, edit-record retrieval, and category task counts into Repository/Service.
- `todos.php` no longer contains direct PDO queries; it uses the service for data access and writes.
- Kept the existing Persian page, POST action names, redirects, flash messages, form field names, filters, sorting choices, and task recurrence semantics.
- Category deletion detaches every item type for the same owner because the SQL snapshot defines a composite FK from `(items.category_id, items.user_id)` to `(categories.id, categories.user_id)`.
- Removed now-unused duplicate recurrence helper functions from `todos.php`.
- Task list pagination is not yet implemented; current behavior still loads the full matching list to avoid changing the existing interface in this stage.

## Checks
- PHP syntax lint passed for all 109 PHP files in the working copy.
- 12 isolated Todos recurrence/validation assertions passed.
- No PDO drivers are installed in this runtime, so no MariaDB integration query or transaction test could be run.
- The SQL query changes were checked against the uploaded `items` and `categories` table definitions and their foreign key.
- No live server or database was changed.

## Deployment status
Not ready for deployment. This is an intermediate development patch pending pagination/performance review, broader regression tests, and database-backed integration testing.
