<?php

namespace Plinth\DeckCore\Core\Report;

/** Explicit opt-out for reports whose business variant must not expose export. */
class DenyReportExportAccessPolicy implements ReportAccessPolicyInterface
{
    public function exportEnabled()
    {
        return false;
    }
}
