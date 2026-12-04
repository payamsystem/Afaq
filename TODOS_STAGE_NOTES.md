# Afaq — Todos pagination and recurrence audit stage

## Source of truth
- Original PHP source: `/mnt/data/my.hmasnavi.ir(1).zip`
- Original database snapshot: `/mnt/data/hmasnavi_my(1).sql`
- Working copy: `/mnt/data/afaq_working`
- Original archive remains unchanged. Changes in this stage are confined to the working copy.

## Files changed in this stage
- `todos.php`
- `app/Modules/Todos/TodosRepository.php`
- `app/Modules/Todos/TodosService.php`
- `tests/todos_pagination_test.php` (new)
- `TODOS_STAGE_NOTES.md`

## Pagination implementation
- Added `TodosService::listTasksPage()` with a fixed supported page size of 30 (service accepts only 20/30/50 for future controlled use; current page uses 30).
- Added `TodosRepository::countTaskList()` and shared criteria construction so the count and row queries use the same owner/filter/category/search predicates.
- Added bounded `LIMIT/OFFSET`; the page number is validated and clamped to the last available page.
- Added deterministic ID tie-breakers to each supported sort order to reduce duplicate/missing rows when records share the same sort value.
- Added Persian UI pagination links while preserving filter, category, search, and sort query parameters.
- Bulk select label now explicitly says “select all on this page”; bulk actions remain capped at 100 IDs.
- Kept the old `listTasks()` method as a compatibility API; the Todos page now uses the paginated method.

## Database index review (based only on uploaded SQL)
Existing `items` indexes include:
- `idx_items_user_type (user_id, item_type)`
- `idx_items_due (user_id, due_at)`
- `idx_items_remind (user_id, remind_at)`
- `idx_items_deleted (user_id, deleted_at)`
- `idx_items_done_date (user_id, item_type, is_done, updated_at)`
- `idx_parent_task (parent_task_id)`
- `fk_items_category_user (category_id, user_id)`

No new index was added. The existing indexes do not perfectly cover every Todos list combination or each `ORDER BY`; search uses leading-wildcard `LIKE` and cannot generally benefit from a normal B-tree title/content index. A composite index must not be added based only on guesswork: it needs `EXPLAIN`/`EXPLAIN ANALYZE` against the actual MariaDB version and representative live row distribution first.

## Recurrence model audit
- The current Todos implementation uses `items.parent_task_id` as a parent/child chain, along with `repeat_type`, `repeat_interval`, `repeat_end_type`, `repeat_end_count`, `repeat_until`, `repeat_weekdays`, and `repeat_count` on `items`.
- The SQL snapshot separately defines `recurrence_rules` and `recurrence_occurrences`, with foreign keys and uniqueness constraints (`uq_recurrence_item`, `uq_recurrence_occurrence`).
- No PHP references to those two recurrence tables were found in the uploaded source. No INSERT data for either recurrence table was found in the SQL snapshot.
- `parent_task_id` has an index but no self-referencing foreign key and no uniqueness constraint on parent/child. The service detects more than one child and cycles during future-chain synchronization, but the schema itself does not enforce a linear chain.
- No migration to the recurrence tables was attempted. The two models must not be merged until the intended semantics, existing production data, and behavior of other modules are established.

## Checks
- Existing recurrence/validation suite: 12 assertions passed.
- New pagination suite: 6 assertions passed using a fake PDO/PDOStatement because this runtime has no PDO drivers.
- PHP syntax lint: all 110 PHP files in the working copy passed.
- No live MariaDB query, execution plan, transaction, or concurrency test was possible in this runtime.
- No server or live database was modified.

## Remaining work
1. Review recurrence edge cases and concurrency/chain integrity in depth.
2. Add focused regression tests for completed, deleted, restored, and permanently deleted occurrences.
3. Obtain real MariaDB execution plans before adding/reordering indexes.
4. Review the user-visible Todos page for paging/filter/edit interaction and then proceed to the next module only after Todos is stable.

## Deployment status
Intermediate development patch only. Not ready for production deployment.
