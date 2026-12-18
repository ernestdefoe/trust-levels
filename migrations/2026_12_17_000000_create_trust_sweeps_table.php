<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

/**
 * Every account the daily sweep cleared, written BEFORE it acts. No foreign
 * key on purpose: the account is deleted right after, and trust_events rows go
 * with it (cascade), so this is the record that stays. Rows older than 180
 * days are pruned by the sweep itself.
 *
 * reason: sfs | held        status: clearing | cleared | failed
 */
return Migration::createTable('trust_sweeps', function (Blueprint $table) {
    $table->increments('id');
    $table->unsignedInteger('user_id');
    $table->string('username', 100);
    $table->string('reason', 10);
    $table->string('status', 10);
    $table->text('data')->nullable();
    $table->dateTime('created_at');

    $table->index('created_at');
});
