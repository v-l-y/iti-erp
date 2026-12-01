<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require __DIR__ . '/../src/Core/bootstrap.php';
$db=Database::connection();
$name=$db->query('SELECT DATABASE()')->fetchColumn();
echo "Target: $name\n";
if (!in_array($name,['iti_erp_test','iti_postman_test'],true)) throw new RuntimeException('Use an isolated test database.');
foreach (['draft_certificate_number'=>'VARCHAR(100) NULL','draft_issued_on'=>'DATE NULL'] as $column=>$definition) {
    $q=$db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?');
    $q->execute(['student_certificates',$column]);
    if ($q->fetchColumn()) {echo "$column already present\n";continue;}
    echo "Add $column\n";
    if (($argv[1]??'')==='--apply') $db->exec("ALTER TABLE student_certificates ADD COLUMN $column $definition");
}
