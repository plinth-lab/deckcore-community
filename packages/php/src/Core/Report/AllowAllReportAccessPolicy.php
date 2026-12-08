<?php

namespace Plinth\DeckCore\Core\Report;

/** Default report access adapter used when a business report has no special restriction. */
class AllowAllReportAccessPolicy implements ReportAccessPolicyInterface
{
    public function exportEnabled()
    {
        return true;
    }
}
