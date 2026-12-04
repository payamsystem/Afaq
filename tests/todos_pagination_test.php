<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/Modules/Todos/TodosRepository.php';
require_once __DIR__ . '/../app/Modules/Todos/TodosService.php';

use App\Modules\Todos\TodosRepository;
use App\Modules\Todos\TodosService;

final class TodosPaginationFakeStatement extends PDOStatement
{
    private string $sql;
    private array $rows = [];

    public function __construct(string $sql)
    {
        $this->sql = $sql;
    }

    public function execute(?array $params = null): bool
    {
        if (strpos($this->sql, 'COUNT(*)') !== false) {
            $this->rows = [['total' => 61]];
        } else {
            $this->rows = array_fill(0, 30, ['id' => 1, 'title' => 'آزمون']);
        }
        return true;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return 61;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

final class TodosPaginationFakePDO extends PDO
{
    public array $queries = [];

    public function __construct() {}

    public function setAttribute(int $attribute, mixed $value): bool
    {
        return true;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return new TodosPaginationFakeStatement($query);
    }
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$pdo = new TodosPaginationFakePDO();
$service = new TodosService(new TodosRepository($pdo));
$pageTwo = $service->listTasksPage(7, 'active', 0, '', 'default', 2, 30);
$assert($pageTwo['total'] === 61, 'Filtered result count must be returned.');
$assert($pageTwo['page'] === 2 && $pageTwo['total_pages'] === 3, 'Page metadata must be calculated correctly.');
$assert($pageTwo['offset'] === 30 && count($pageTwo['items']) === 30, 'Second page must use offset 30 and return bounded rows.');
$assert(strpos(end($pdo->queries), 'LIMIT 30 OFFSET 30') !== false, 'Second page SQL must be bounded by LIMIT/OFFSET.');

$pageTooHigh = $service->listTasksPage(7, 'active', 0, '', 'default', 99, 30);
$assert($pageTooHigh['page'] === 3 && $pageTooHigh['offset'] === 60, 'Out-of-range page must clamp to the final page.');
$assert(strpos(end($pdo->queries), 'LIMIT 30 OFFSET 60') !== false, 'Clamped page SQL must use the final offset.');

echo "6 Todos pagination assertions passed.\n";
