# ECW_LAST_RUN_RETRIES_DETECTION: a binary that cannot run fails the last run too, leaving the upload processing.
BEGIN {
    $from = q~            } catch (\moodle_exception $e) {
                if ($lastrun && $e->errorcode === 'ffprobemissing') {~;
    $to = q~            } catch (\moodle_exception $e) {
                if (false) {~;
}
s/\Q$from\E/$to/;
