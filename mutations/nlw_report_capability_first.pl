# NLW_report_capability_first: The report asks for the capability before the login.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        require_login($course, true, $cm);
~;
    $to = q~        require_capability("$capabilityprefix:viewreport", $context);
        require_login($course, true, $cm);
~;
}
s/\Q$from\E/$to/;
