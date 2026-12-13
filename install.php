<?php
// One-time installer: creates the spots tables (and, in
// standalone mode, seeds the roster from members.csv if one
// is present). DELETE THIS FILE after running it, exactly
// like chat/awards. Safe to run twice.
require_once __DIR__ . '/db.php';
header('Content-Type: text/plain; charset=utf-8');
try {
    $pdo = fpspot_db();
    echo "Database: " . fpspot_db_path() . "\n";
    echo "Mode: " . (fpspot_is_shared() ? "shared awards database" : "standalone") . "\n";
    echo "Spots tables ready.\n";
    if (!fpspot_is_shared() && is_readable(FPSPOT_MEMBERS_CSV)) {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM members")->fetchColumn();
        if ($count === 0) {
            $fh = fopen(FPSPOT_MEMBERS_CSV, 'r');
            $header = fgetcsv($fh);
            $ins = $pdo->prepare("INSERT INTO members
                (fpn, callsign, firstname, state, is_sk, is_admin)
                VALUES (:f,:c,:n,:s,:sk,:ad)");
            $n = 0;
            $pdo->beginTransaction();
            while (($row = fgetcsv($fh)) !== false) {
                if (count($row) < 6) continue;
                // CSV may carry either sign; store negative.
                $ins->execute(array(':f' => fpspot_fpn($row[0]),
                    ':c' => strtoupper(trim($row[1])), ':n' => trim($row[2]),
                    ':s' => trim($row[3]), ':sk' => (int)$row[4], ':ad' => (int)$row[5]));
                $n++;
            }
            $pdo->commit();
            fclose($fh);
            echo "Seeded roster: $n members.\n";
        } else {
            echo "Roster already seeded ($count members), left alone.\n";
        }
    }
    echo "\nDELETE install.php now, then open index.php.\n";
    echo "Cluster relay ships DISABLED - see README.md before enabling.\n";
} catch (Exception $e) {
    http_response_code(500);
    echo "Install failed: " . $e->getMessage() . "\n";
}
