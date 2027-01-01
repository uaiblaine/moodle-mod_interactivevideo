# SA_types_any_level: get_all_contenttypes answers for a context that is no activity's.
# The pattern stops at the next case, so it can only change the action it names.
s/(\n    case 'get_all_contenttypes':(?:(?!\n    case ').)*?)if \(\$context\->contextlevel != CONTEXT_MODULE\) \{/$1if (false) {/s;
