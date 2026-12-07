<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
$p = App\Models\Purchase::query()->latest()->first();
echo $p ? json_encode(['id'=>$p->id,'public_id'=>$p->public_id,'status'=>$p->status->value,'router'=>$p->router?->public_id,'meta'=>$p->metadata], JSON_PRETTY_PRINT) : 'none';
