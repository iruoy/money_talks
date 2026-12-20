<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Twig\Components\ExchangeRateHistory as HistoryComponent;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;

#[AsLiveComponent('Admin:ExchangeRateHistory', template: 'components/ExchangeRateHistory.html.twig')]
final class ExchangeRateHistory extends HistoryComponent
{
    #[LiveAction]
    public function switchDirection(): void
    {
        [$this->sourceCode, $this->targetCode] = [$this->targetCode, $this->sourceCode];
        $this->resetQuotes();
    }
}
