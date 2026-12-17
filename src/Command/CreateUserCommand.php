<?php

namespace App\Command;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

#[AsCommand(name: 'padm:user:create', description: 'Create a user.')]
class CreateUserCommand extends Command {
	public function __construct(private PasswordHasherFactoryInterface $passwordHasherFactory, private EntityManagerInterface $entityManager) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setDefinition([
			new InputArgument('username', InputArgument::REQUIRED, 'The username'),
		])
			->setHelp('This command allows you to create a user.')
		;
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$username = $input->getArgument('username');
		if (!$input->isInteractive()) {
			$output->writeln('<error>Run this command interactively to enter the password securely.</error>');

			return Command::FAILURE;
		}

		$question = new Question('Please choose a password: ');
		$question->setHidden(true)->setHiddenFallback(false);
		$question->setValidator(static function (?string $password): string {
			if ($password === null || $password === '') {
				throw new \RuntimeException('Password cannot be empty.');
			}

			return $password;
		});
		$password = $this->getHelper('question')->ask($input, $output, $question);

		$passwordHasher = $this->passwordHasherFactory->getPasswordHasher(User::class);
		$hashedPassword = $passwordHasher->hash($password);

		$user = new User();
		$user->setUsername($username);
		$user->setPassword($hashedPassword);
		$this->entityManager->persist($user);
		$this->entityManager->flush();

		$output->writeln(\sprintf('Created user <comment>%s</comment>', $username));

		return 0;
	}

	protected function interact(InputInterface $input, OutputInterface $output): void {
		$questions = [];

		if (!$input->getArgument('username')) {
			$question = new Question('Please choose a username: ');
			$question->setValidator(function ($username) {
				if (empty($username)) {
					throw new \Exception('Username can not be empty');
				}

				return $username;
			});
			$questions['username'] = $question;
		}

		$helper = $this->getHelper('question');
		\assert($helper instanceof QuestionHelper);

		foreach ($questions as $name => $question) {
			$answer = $helper->ask($input, $output, $question);
			$input->setArgument($name, $answer);
		}
	}
}
