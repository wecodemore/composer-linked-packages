<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages;

final class CommandProvider implements \Composer\Plugin\Capability\CommandProvider
{
    /**
     * @return list<\Composer\Command\BaseCommand>
     */
    public function getCommands(): array
    {
        return [
            new Command\LinkCommand(),
            new Command\UnlinkCommand(),
            new Command\UseLinksCommand(),
            new Command\RequireLinkCommand(),
            new Command\RemoveLinkCommand(),
        ];
    }
}
