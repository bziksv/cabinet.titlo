<?php

namespace Tests\Unit;

use App\Classes\Monitoring\MonitoringGroupSummary;
use App\Http\Controllers\MonitoringGroupsController;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use PDO;
use PHPUnit\Framework\TestCase;

class MonitoringGroupSummaryTest extends TestCase
{
    public function test_summary_uses_one_date_and_all_group_keywords(): void
    {
        $db = $this->database();
        $db->statement("INSERT INTO monitoring_positions VALUES
            (1, 1, 2, 1, '2026-12-09 08:00:00'),
            (2, 1, 1, 3, '2026-12-10 08:00:00'),
            (3, 1, 1, 7, '2026-12-10 09:00:00'),
            (4, 1, 3, 101, '2026-12-10 08:00:00'),
            (5, 2, 2, 1, '2026-12-11 08:00:00'),
            (6, 1, 5, 1, '2026-12-11 08:00:00'),
            (7, 1, 4, 0, '2026-12-10 08:00:00')");

        $summary = MonitoringGroupSummary::build($db, 91, 1);
        $this->assertSame('2026-12-10', $summary['date']);
        $rows = $summary['rows']->keyBy('id');
        $this->assertCount(2, $rows);
        $this->assertSame(4, $rows[1]->total);
        $this->assertSame(0, $rows[1]->top_3);
        $this->assertSame(1, $rows[1]->top_10);
        $this->assertSame(25.0, $rows[1]->top_10_percent);
        $this->assertSame(1, $rows[1]->top_100);
        $this->assertSame(54.0, $rows[1]->average);
        $this->assertSame(0, $rows[2]->total);
        $this->assertNull($rows[2]->top_10_percent);
    }

    public function test_groups_table_returns_metrics_alongside_management_data(): void
    {
        $db = $this->database();
        $db->statement("INSERT INTO monitoring_positions VALUES (1, 1, 1, 7, '2026-12-10 08:00:00'), (2, 2, 1, 1, '2026-12-11 08:00:00')");
        $controller = new class($db) extends MonitoringGroupsController {
            public function __construct($db)
            {
                $this->project = new class($db) {
                    public $id = 91;
                    public $groups;
                    public $searchengines;
                    private $db;

                    public function __construct($db)
                    {
                        $this->db = $db;
                        $this->groups = collect();
                        $this->searchengines = collect([(object) ['id' => 1], (object) ['id' => 2]]);
                    }

                    public function getConnection() { return $this->db; }
                    public function loadMissing($relation) { return $this; }
                };
                $this->groups = collect([(object) ['id' => 1, 'queries' => 4, 'users' => [['id' => 7]], 'created' => 'вчера']]);
            }

            public function getUsersOptions() { return []; }
        };

        $result = $controller->getDataTable(Request::create('/monitoring/91/groups?region=2', 'POST'));
        $this->assertSame('2026-12-11', $result['snapshot_date']);
        $row = $result['data']->first();
        $this->assertSame(25.0, $row->top_10_percent);
        $this->assertSame(1, $row->top_1);
        $this->assertSame([['id' => 7]], $row->users);
        $this->assertSame('вчера', $row->created);
    }

    public function test_missing_snapshot_keeps_keyword_counts_but_not_metrics(): void
    {
        $summary = MonitoringGroupSummary::build($this->database(), 91, 1);
        $this->assertNull($summary['date']);
        $row = $summary['rows']->first();
        $this->assertSame(4, $row->total);
        $this->assertNull($row->top_10_percent);
        $this->assertNull($row->average);
    }

    private function database(): SQLiteConnection
    {
        $db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $db->statement('CREATE TABLE monitoring_groups (id INTEGER, monitoring_project_id INTEGER, name TEXT)');
        $db->statement('CREATE TABLE monitoring_keywords (id INTEGER, monitoring_project_id INTEGER, monitoring_group_id INTEGER)');
        $db->statement('CREATE TABLE monitoring_positions (id INTEGER PRIMARY KEY, monitoring_searchengine_id INTEGER, monitoring_keyword_id INTEGER, position INTEGER, created_at TEXT)');
        $db->statement("INSERT INTO monitoring_groups VALUES (1,91,'А'),(2,91,'Б'),(3,92,'В')");
        $db->statement('INSERT INTO monitoring_keywords VALUES (1,91,1),(2,91,1),(3,91,1),(4,91,1),(5,92,1)');
        return $db;
    }
}
