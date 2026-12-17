<?php

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

#[AsCommand(name: 'padm:setup', description: 'PowerADM Setup')]
class SetupCommand extends Command {
	public function __construct(
		#[Autowire('%kernel.secret%')]
		#[\SensitiveParameter]
		private readonly ?string $appSecret,
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setHelp('This command is used to setup PowerADM.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if (!$this->appSecret || $this->appSecret === 'ThisTokenIsNotSoSecretChangeIt') {
			$output->writeln('Generating APP_SECRET...');
			$secret = bin2hex(random_bytes(32));
			$path = $this->projectDir.'/.env.local';
			$source = file_exists($path) ? $path : $path.'.dist';
			try {
				$filesystem = new Filesystem();
				$env = file_exists($source) ? $filesystem->readFile($source) : '';
				$env = preg_replace('/^\h*(?:export\h+)?APP_SECRET\h*=.*(?:\R|$)/m', '', $env);
				$filesystem->dumpFile($path, ($env !== '' ? rtrim($env, "\r\n")."\n" : '').'APP_SECRET='.$secret."\n");
			} catch (\RuntimeException) {
				$output->writeln('<error>Could not save APP_SECRET to .env.local.</error>');

				return Command::FAILURE;
			}
		} else {
			$output->writeln('APP_SECRET already set.');
		}
		$output->writeln('Setup complete!');

		return 0;
	}
}
