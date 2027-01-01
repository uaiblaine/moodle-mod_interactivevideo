# RL_INSTANCE_DELETE_KEEPS_RETRIES: deleting an activity leaves its learners on the reconciler's retry list.
BEGIN {
    $from = q~    \mod_interactivevideo\local\reconciler_state::forget_learners([$id]);~;
    $to = q~    // Mutated: the retry entries stay.~;
}
s/\Q$from\E/$to/;
