<?php

declare(strict_types=1);

namespace Tests\Fixtures;

final class NzbUpload
{
    public const XML = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <!DOCTYPE nzb PUBLIC "-//newzBin//DTD NZB 1.1//EN" "http://www.newzbin.com/DTD/nzb/nzb-1.1.dtd">
        <nzb xmlns="http://www.newzbin.com/DTD/2003/nzb">
            <head><meta type="category">5030</meta></head>
            <file poster="Example" date="1700000000" subject="Release.mkv yEnc (1/3)">
                <groups><group>alt.binaries.test</group></groups>
                <segments>
                    <segment bytes="1024" number="3">part3@example.test</segment>
                    <segment bytes="2048" number="1">part1@example.test</segment>
                </segments>
            </file>
        </nzb>
        XML;
}
