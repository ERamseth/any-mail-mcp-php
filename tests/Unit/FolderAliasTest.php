<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Unit;

use AnyMailMcp\Mail\Imap;
use AnyMailMcp\UserError;
use PHPUnit\Framework\TestCase;

final class FolderAliasTest extends TestCase
{
    private function imap(array $folders, array $configured = []): Imap
    {
        $im = new Imap(['folders' => $configured]);
        $rows = [];
        foreach ($folders as $name => $role) {
            $rows[] = ['name' => $name, 'delimiter' => '.', 'special' => $role, 'flags' => []];
        }
        (new \ReflectionProperty(Imap::class, 'folderCache'))->setValue($im, $rows);
        return $im;
    }

    public function testExactNamesWinOverRoles(): void
    {
        $im = $this->imap(['Sent' => null, 'INBOX.Sent' => 'sent']);
        $this->assertSame('Sent', $im->resolveFolderName('Sent'));
        $this->assertSame('INBOX.Sent', $im->resolveFolderName('INBOX.Sent'));
        $this->assertSame('Clients.Sent', $im->resolveFolderName('Clients.Sent'));
    }

    public function testUniqueRolesAndConfiguredNames(): void
    {
        $im = $this->imap(['Envoyés' => 'sent', 'Entwürfe' => 'drafts', 'Deleted' => 'trash', 'Junk Mail' => 'junk']);
        foreach (['Sent' => 'Envoyés', 'Drafts' => 'Entwürfe', 'Trash' => 'Deleted', 'Spam' => 'Junk Mail'] as $alias => $actual) {
            $this->assertSame($actual, $im->resolveFolderName($alias));
        }
        $im = $this->imap(['Personal' => 'sent', 'Team' => 'sent'], ['sent' => 'Team']);
        $this->assertSame('Team', $im->resolveFolderName('Sent'));
    }

    public function testKnownPrefixedRoles(): void
    {
        $im = $this->imap(['INBOX.Sent' => null, 'INBOX/Drafts' => null, 'INBOX.Trash' => null, 'INBOX.Junk' => null]);
        foreach (['Sent' => 'INBOX.Sent', 'Drafts' => 'INBOX/Drafts', 'Trash' => 'INBOX.Trash', 'Spam' => 'INBOX.Junk'] as $alias => $actual) {
            $this->assertSame($actual, $im->resolveFolderName($alias));
        }
    }

    public function testMissingAndAmbiguousMappingsAreRejected(): void
    {
        foreach ([
            $this->imap(['Clients.Sent' => null]),
            $this->imap(['One' => 'sent', 'Two' => 'sent']),
            $this->imap(['INBOX.Sent' => null, 'INBOX/Sent' => null]),
            $this->imap(['INBOX.Sent' => 'sent'], ['sent' => 'Missing']),
        ] as $im) {
            try {
                $im->resolveFolderName('Sent');
                $this->fail('Missing or ambiguous alias accepted');
            } catch (UserError $e) {
                $this->assertSame('Folder not found: "Sent". Use list_folders to see the exact names.', $e->getMessage());
            }
        }
    }

    public function testNonSelectableRoleIsNotAnAliasTarget(): void
    {
        $im = $this->imap(['Container' => 'sent']);
        $property = new \ReflectionProperty(Imap::class, 'folderCache');
        $folders = $property->getValue($im);
        $folders[0]['flags'] = ['\\Noselect'];
        $property->setValue($im, $folders);
        $this->expectException(UserError::class);
        $this->expectExceptionMessage('Use list_folders');
        $im->resolveFolderName('Sent');
    }
}
