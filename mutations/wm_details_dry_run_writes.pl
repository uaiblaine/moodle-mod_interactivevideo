# WM_details_dry_run_writes: A dry run of the details pass writes the repair.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                            (bool) $options['dryrun'],
                            $sweep->report,
                            false,
                            $summary,
                            true~;
    $to = q~                            false,
                            $sweep->report,
                            false,
                            $summary,
                            true~;
}
s/\Q$from\E/$to/;
