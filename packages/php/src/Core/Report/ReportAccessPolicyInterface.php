<?php

namespace Plinth\DeckCore\Core\Report;

/** Framework report access contract; business policies only override capabilities that actually differ. */
interface ReportAccessPolicyInterface
{
    /** Whether schema and direct HTTP requests may expose report export. */
    public function exportEnabled();
}
