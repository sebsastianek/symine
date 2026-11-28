<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * symine:install on var/test{TEST_TOKEN}.db (a copy of the seeded database, reinstalled with --force): the admin
 * account gets a random password printed once, or the one of --admin-password, never admin/admin.
 */
final class InstallCommandTest extends KernelTestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        $project = \dirname(__DIR__, 2);
        copy($project.'/tests/fixtures/symine-seeded.db', $project.'/var/test'.($_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN') ?: '').'.db');
        self::bootKernel();
        $this->tester = new CommandTester((new Application(self::$kernel))->find('symine:install'));
    }

    /** Runs the command (as a fresh process would: nothing in the identity map) */
    private function install(array $input, array $options = []): int
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $this->tester->execute($input, $options + ['interactive' => false]);
    }

    private function admin(): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $admin = $em->getRepository(User::class)->findOneBy(['login' => 'admin']);
        self::assertNotNull($admin);

        return $admin;
    }

    private function passwordValid(User $user, string $password): bool
    {
        return self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $password);
    }

    public function testRandomAdminPasswordPrintedOnce(): void
    {
        self::assertSame(0, $this->install(['--force' => true, '--no-default-data' => true]));
        $output = $this->tester->getDisplay();
        self::assertSame(1, preg_match('/Administrator password: ([A-Za-z0-9]{20})\b/', $output, $m), $output);
        self::assertSame(1, substr_count($output, $m[1]), 'printed once');
        $admin = $this->admin();
        self::assertTrue($admin->admin);
        self::assertTrue($admin->mustChangePasswd);
        self::assertTrue($this->passwordValid($admin, $m[1]));
        self::assertFalse($this->passwordValid($admin, 'admin'), 'no admin/admin account');

        // the password is printed even with --quiet
        self::assertSame(0, $this->install(['--force' => true, '--no-default-data' => true], ['verbosity' => OutputInterface::VERBOSITY_QUIET]));
        self::assertSame(1, preg_match('/Administrator password: ([A-Za-z0-9]{20})\b/', $this->tester->getDisplay(), $quiet));
        self::assertNotSame($m[1], $quiet[1]);
        self::assertTrue($this->passwordValid($this->admin(), $quiet[1]));
    }

    public function testExplicitAdminPassword(): void
    {
        self::assertSame(0, $this->install(['--force' => true, '--no-default-data' => true, '--admin-password' => 'admin']));
        self::assertStringNotContainsString('Administrator password', $this->tester->getDisplay());
        $admin = $this->admin();
        self::assertTrue($admin->mustChangePasswd);
        self::assertTrue($this->passwordValid($admin, 'admin'));

        self::assertSame(1, $this->install(['--force' => true, '--admin-password' => '']));
        self::assertStringContainsString('must not be empty', $this->tester->getDisplay());
        self::assertSame(1, $this->install(['--admin-password' => 'x']), 'already installed');
    }
}
