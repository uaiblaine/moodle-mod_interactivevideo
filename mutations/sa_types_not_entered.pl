# SA_types_not_entered: get_all_contenttypes does not enter the activity.
# The pattern stops at the next case, so it can only change the action it names.
s/(\n    case 'get_all_contenttypes':(?:(?!\n    case ').)*?)        require_login\(\$typescm\->course, false, \$typescm\);/$1/s;
