# WL_details_two_rows_locked: The details probe sends a learner with two rows to the locked repair.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
# The details probe is the second of the two probes that read $completions; the first, in sweep_logs(), is left.
BEGIN {
    $from = q~                $completions = [];
                $rows = $DB->get_recordset_sql(
                    "SELECT c.id, c.cmid, c.userid, c.completeditems, c.completiondetails
                       FROM (SELECT DISTINCT cmid, userid
                               FROM {interactivevideo_completion}~;
}
s/(\Q$from\E.*?)if \(count\(\$records\) > 1\) \{/${1}if (false) {/s;
