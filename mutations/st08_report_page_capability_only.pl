# ST08_report_page_capability_only: The report page asks viewreport alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff($context, "$capabilityprefix:viewreport");
~;
    $to = q~        require_capability("$capabilityprefix:viewreport", $context);
~;
}
s/\Q$from\E/$to/;
