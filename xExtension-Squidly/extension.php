<?php
declare(strict_types=1);

/** System extension entry point. Dependency bundle is built reproducibly from the lockfile. */
final class SquidlyExtension extends Minz_Extension {
    public function init(): void {
        parent::init();
        $autoload=__DIR__.'/vendor/autoload.php';
        if (!is_file($autoload)) {
            Minz_Log::warning('Squidly dependency bundle is missing; build the extension first.');
            return;
        }
        require_once $autoload;
        $this->registerController('squidly');
        if(\Squidly\Events\Service::available()){
            $this->registerHook(Minz_HookType::EntryBeforeInsert,\Squidly\Events\Service::beforeInsert(...));
            $this->registerHook(Minz_HookType::FeedsAfterActualize,\Squidly\Events\Service::afterRefresh(...));
        }
        $this->registerHook(Minz_HookType::ApiMisc, \Squidly\App::handle(...));
        $this->registerHook(Minz_HookType::MenuConfigurationEntry, static fn()=>'<li class="item"><a href="' . \Squidly\App::e(Minz_Url::display(['c'=>'squidly','a'=>'account'])) . '">Squidly connected apps</a></li>');
    }
}
