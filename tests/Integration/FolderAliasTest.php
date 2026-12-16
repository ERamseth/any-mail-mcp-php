<?php
declare(strict_types=1);

namespace AnyMailMcp\Tests\Integration;

use AnyMailMcp\Approvals;
use AnyMailMcp\Crypto;
use AnyMailMcp\Tools;
use AnyMailMcp\UserError;
use PHPUnit\Framework\TestCase;

final class FolderAliasTest extends TestCase
{
    public function testAliasesReturnRealNamesAndFolderManagementStaysLiteral(): void
    {
        TestEnv::skipUnlessAvailable($this);
        TestEnv::resetMailbox('alice');
        $dir = TestEnv::dataDir();
        try {
            $cfg = TestEnv::install($dir);
            $tools = Tools::create($cfg, new Crypto($dir), 'https://mail.example.test');
            $im = $tools->mail()->imap($tools->mail()->account('alice@example.test'));
            $im->renameFolder('Sent', 'INBOX.Sent');
            for ($i = 0; $i < 25; $i++) {
                $im->append('INBOX.Sent', "From: alice@example.test\r\nTo: bob@example.test\r\nSubject: Alias $i\r\n\r\nTest");
            }
            $args = ['account' => 'alice@example.test', 'folder' => 'Sent'];
            $page = $tools->call('list_messages', $args);
            $this->assertSame('INBOX.Sent', $page['folder']);
            $this->assertSame(20, $page['returned']); // omitted limit keeps its default
            $this->assertTrue($page['has_more']);
            $this->assertSame(25, $tools->call('list_messages', $args + ['limit' => 100])['returned']);
            $this->assertSame(1, $tools->call('list_messages', $args + ['limit' => 1])['returned']);
            $uid = $page['messages'][0]['uid'];
            $this->assertSame('INBOX.Sent', $tools->call('read_message', $args + ['uid' => $uid])['folder']);
            $this->assertSame('INBOX.Sent', $tools->call('set_flags', $args + ['uid' => $uid, 'seen' => true])['folder']);
            try {
                $tools->call('move_messages', $args + ['uid' => $uid, 'target_folder' => 'INBOX.Sent']);
                $this->fail('Alias must not bypass the same-folder check');
            } catch (UserError $e) {
                $this->assertSame('Source and target folder are the same', $e->getMessage());
            }
            $tools->call('move_messages', $args + ['uid' => $uid, 'target_folder' => 'INBOX']);
            $inbox = $tools->call('list_messages', ['account' => 'alice@example.test']);
            $this->assertSame('INBOX.Sent', $tools->call('move_messages', ['account' => 'alice@example.test',
                'uid' => $inbox['messages'][0]['uid'], 'target_folder' => 'Sent'])['to']);
            foreach (['rename_folder', 'delete_folder'] as $tool) {
                try {
                    $tools->call($tool, $args + ($tool === 'rename_folder' ? ['new_name' => 'Other'] : []));
                    $this->fail('Folder management must not resolve aliases');
                } catch (UserError $e) {
                    $this->assertStringContainsString('Folder not found: "Sent"', $e->getMessage());
                }
            }
            $this->assertSame('Sent', $tools->call('create_folder', $args)['created']);
            $names = array_column($tools->call('list_folders', ['account' => 'alice@example.test'])['folders'], 'name');
            $this->assertContains('Sent', $names);
            $this->assertContains('INBOX.Sent', $names);
        } finally {
            // GreenMail cannot delete folders still selected by another connection.
            if (isset($im)) {
                $names = array_column($im->folders(), 'name');
                if (in_array('INBOX.Sent', $names, true)) {
                    if (in_array('Sent', $names, true)) {
                        $im->deleteFolder('Sent');
                    }
                    $im->renameFolder('INBOX.Sent', 'Sent');
                }
                $im->mailbox()->disconnect();
            }
            TestEnv::rmrf($dir);
            putenv('ANY_MAIL_MCP_DATA');
        }
    }

    public function testTrashAliasStillRequiresApprovalForPermanentDeletion(): void
    {
        TestEnv::skipUnlessAvailable($this);
        TestEnv::resetMailbox('alice');
        $dir = TestEnv::dataDir();
        try {
            $cfg = TestEnv::install($dir);
            $tools = Tools::create($cfg, new Crypto($dir), 'https://mail.example.test', null,
                ['id' => 'tester', 'name' => 'Tester', 'app' => 'Test']);
            $im = $tools->mail()->imap($tools->mail()->account('alice@example.test'));
            $im->renameFolder('Trash', 'INBOX.Trash');
            $uid = $im->append('INBOX.Trash', "From: alice@example.test\r\nSubject: Keep until approved\r\n\r\nTest");
            $this->assertNotNull($uid);
            $held = $tools->call('delete_messages', ['account' => 'alice@example.test', 'folder' => 'Trash', 'uid' => $uid]);
            $this->assertTrue($held['pending_approval']);
            $this->assertSame('Permanent deletion cannot be undone.', $held['reason']);
            $id = substr($held['approval_url'], strpos($held['approval_url'], '#a-') + 3);
            $pending = (new Approvals($dir))->get($id);
            $this->assertSame('INBOX.Trash', $pending['args']['folder']);
            $this->assertSame([$uid], $im->search('INBOX.Trash', []));
        } finally {
            if (isset($im)) {
                $im->renameFolder('INBOX.Trash', 'Trash');
                $im->mailbox()->disconnect();
            }
            TestEnv::rmrf($dir);
            putenv('ANY_MAIL_MCP_DATA');
        }
    }
}
