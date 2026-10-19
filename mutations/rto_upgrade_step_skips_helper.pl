# RTO_upgrade_step_skips_helper: the upgrade step never runs the clean-up.
BEGIN {
    $from = q~        interactivevideo_delete_background_report_exports();
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
