# VJ_state_dry_run_writes: A state dry run runs the post-commit work.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                if ($options['dryrun']) {
                    continue;
                }
                try {
                    self::after_commit($cmid, $userid, true, (bool) $options['backdatecompletion'], $summary);~;
    $to = q~                try {
                    self::after_commit($cmid, $userid, true, (bool) $options['backdatecompletion'], $summary);~;
}
s/\Q$from\E/$to/;
