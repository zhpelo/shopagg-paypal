<?php
declare(strict_types=1);

namespace Shopagg\PayPal;

use App\Plugins\Contracts\PluginInterface;
use App\Plugins\PluginContext;

final class PayPalPlugin implements PluginInterface
{
    public function activate(PluginContext $context): void {}
    public function deactivate(PluginContext $context): void {}
    public function uninstall(PluginContext $context): void {}
}
