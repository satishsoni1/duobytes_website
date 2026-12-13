<?php
/* WhatsApp campaign scheduler. Run every minute from Hostinger › Advanced › Cron Jobs:
     php /path/to/public_html/admin/wa-cron.php
   or call https://www.duobytes.in/admin/wa-cron.php?key=YOUR_KEY (key shown in Admin › WhatsApp › Campaigns). */
declare(strict_types=1);
require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/wa_marketing.php';

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store');
    if (!configured() || !hash_equals(wa_cron_key(), (string)($_GET['key'] ?? ''))) { http_response_code(403); exit("Forbidden\n"); }
}
if (!configured()) { fwrite(STDERR, "Admin not configured\n"); exit(1); }
@set_time_limit(70);
wa_schema();
if (!wa_configured()) exit("WhatsApp not configured\n");
foreach (wa_cron_run(PHP_SAPI === 'cli' ? 50.0 : 25.0) as $k => $v) echo "campaign $k: $v\n";
echo "ok " . date('Y-m-d H:i:s') . "\n";
