<?php

namespace App\Console\Commands;

use App\Services\Licence;
use Illuminate\Console\Command;
use RuntimeException;

/** For the technician at the school's computer; the Licence page does the same. */
class LicenceLoad extends Command
{
    protected $signature = 'licence:load {file? : The list of codes made by EdutrustPay} {--code= : A code to enter as well}';

    protected $description = 'Load the school\'s list of licence codes, enter a code, and say how the licence stands';

    public function handle(Licence $licence): int
    {
        try {
            if ($file = $this->argument('file')) {
                if (! is_file($file)) {
                    throw new RuntimeException("There is no file {$file}.");
                }
                $this->info('Loaded the list of '.$licence->load((string) file_get_contents($file))->school().'.');
            }
            if ($code = $this->option('code')) {
                $this->info('Accepted: '.$licence->enter($code, null).'.');
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $now = $licence->now();
        $this->line('Licence: '.$now['state'].($now['until'] ? ', until '.$now['until']->toDateString() : '').($now['pupils'] ? ', '.$now['pupils'].' pupils' : '').'; on the roll: '.Licence::onRoll()->count().'.');

        return self::SUCCESS;
    }
}
