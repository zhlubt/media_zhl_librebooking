<?php

declare(strict_types=1);

require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlTypeInfo.php');

class ZhlTypeInfoTest extends TestBase
{
    /** Reader-Reihenfolge in Resolve(): Geräte, Typ-Map, Info-Map, (nur Mail) Hinweis-Map. */
    private function seed(bool $withHintRows): void
    {
        $this->db->SetRow(0, [['resource_id' => 72, 'name' => 'ZHL Podcaststudio'], ['resource_id' => 45, 'name' => 'DJI mic 1']]);
        $this->db->SetRow(1, [['rid' => 72, 't' => 'Podcaststudio'], ['rid' => 45, 't' => 'Funkmikrofon']]);
        $this->db->SetRow(2, [
            ['type_label' => 'Podcaststudio', 'info_url' => 'https://example.test/podcaststudio/', 'info_text' => 'Anleitung'],
            ['type_label' => 'Funkmikrofon', 'info_url' => 'https://example.test/djimic/', 'info_text' => ''],
        ]);
        if ($withHintRows) {
            $this->db->SetRow(3, [['type_label' => 'Podcaststudio', 'mail_hint' => 'Code <1234>']]);
        }
    }

    public function testForReferenceNeverLoadsHints(): void
    {
        $this->seed(true);

        $infos = ZhlTypeInfo::ForReference($this->db, 'REF1');

        $this->assertCount(2, $infos);
        $this->assertSame('', $infos[0]['hint']);
        $this->assertCount(3, $this->db->_Commands, 'keine Hinweis-Abfrage für Seiten-Pfade');
        foreach ($this->db->_Commands as $cmd) {
            $this->assertStringNotContainsString('mail_hint', $cmd->GetQuery());
        }
    }

    public function testForReferenceForEmailLoadsHintPerType(): void
    {
        $this->seed(true);

        $infos = ZhlTypeInfo::ForReferenceForEmail($this->db, 'REF1');

        $this->assertSame('Code <1234>', $infos[0]['hint']);
        $this->assertSame('', $infos[1]['hint']);
        $this->assertCount(4, $this->db->_Commands);
        $this->assertStringNotContainsString('mail_hint', $this->db->_Commands[2]->GetQuery(), 'Info-Map (auch für Tooltips) bleibt ohne Hinweis');
        $hintSql = $this->db->_Commands[3]->GetQuery();
        $this->assertStringContainsString('mail_hint', $hintSql);
        $this->assertStringContainsString('active = 1', $hintSql);
    }

    public function testBundleTooltipMapNeverSelectsHint(): void
    {
        ZhlTypeInfo::Map($this->db);

        $this->assertStringNotContainsString('mail_hint', $this->db->_LastCommand->GetQuery());
    }

    public function testDedupKeepsHintOnlyEntriesAndDropsEmptyOnes(): void
    {
        $items = ZhlTypeInfo::DedupByType([
            ['device' => 'A', 'type' => 'Podcaststudio', 'url' => '', 'text' => '', 'hint' => 'Code 1'],
            ['device' => 'B', 'type' => 'Stativ', 'url' => '', 'text' => '', 'hint' => ''],
            ['device' => 'C', 'type' => 'Alt', 'url' => 'https://example.test/alt/', 'text' => ''],
        ]);

        $this->assertCount(2, $items);
        $this->assertSame('Podcaststudio', $items[0]['label']);
        $this->assertSame('', $items[1]['hint']);
    }

    public function testEmailHtmlEscapesHintAndShowsButtonOnlyWithUrl(): void
    {
        $html = ZhlTypeInfo::EmailListHtml([
            ['device' => 'A', 'type' => 'Podcaststudio', 'url' => '', 'text' => '', 'hint' => 'Code <b>1</b>'],
        ]);

        $this->assertStringContainsString('Code &lt;b&gt;1&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('Anleitung ansehen', $html);
    }
}
