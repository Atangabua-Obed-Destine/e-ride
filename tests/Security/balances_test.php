<?php
/*
 * Two payments at the same moment both count: balances are saved as additions.
 * Rolled back. Run from anywhere: php tests/Security/balances_test.php
 */
require __DIR__ . '/../Support/boot.php';

use App\Lib\NextNumber;
use Modules\UserManagement\Entities\UserAccount;

run(function () {
    $driver = person('Paid Driver', 'driver');
    UserAccount::where('user_id', $driver->id)->update(['receivable_balance' => 1000, 'wallet_balance' => 50]);
    $read = fn() => UserAccount::where('user_id', $driver->id)->first();
    // Two requests read the same account, then both save.
    $a = $read();
    $b = $read();
    $a->receivable_balance += 500;
    $a->save();
    $b->receivable_balance += 300;
    $b->wallet_balance -= 20;
    $b->save();
    check('500 and 300 on 1000 make 1800, not 1300', (float)$read()->receivable_balance === 1800.0, $read()->receivable_balance);
    check('the wallet too', (float)$read()->wallet_balance === 30.0);
    $a->receivable_balance -= 100;
    $a->save();
    check('saving again adds only the new change', (float)$read()->receivable_balance === 1700.0, $read()->receivable_balance);
    $a->save();
    check('saving with nothing changed changes nothing', (float)$read()->receivable_balance === 1700.0);
    $c = $read();
    $c->receivable_balance = 0;
    $a->receivable_balance += 40;
    $a->save();
    $c->save();
    check('paying out what was read keeps what came in meanwhile', (float)$read()->receivable_balance === 40.0, $read()->receivable_balance);
    $c = $read();
    $c->increment('receivable_balance', 5);
    check('increment still works', (float)$read()->receivable_balance === 45.0);
    $c = $read();
    $c->update(['receivable_balance' => 45, 'pending_balance' => 10.55]);
    check('update() as before, with cents', (float)$read()->pending_balance === 10.55 && (float)$read()->receivable_balance === 45.0);

    $one = NextNumber::take(NextNumber::TRIPS, fn() => 0);
    $two = NextNumber::take(NextNumber::TRIPS, fn() => 0);
    check('trip numbers never repeat', $two === $one + 1 && $one > 99999, [$one, $two]);
    check('and follow the highest in use when the counter is missing', NextNumber::take('no_such_table', fn() => 41) === 42);
});
