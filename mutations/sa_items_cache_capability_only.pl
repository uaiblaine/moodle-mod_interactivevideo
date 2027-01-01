# SA_items_cache_capability_only: update_ivitems_cache asks the capability alone.
# The pattern stops at the next case, so it can only change the action it names.
s/(\n    case 'update_ivitems_cache':(?:(?!\n    case ').)*?)\\mod_interactivevideo\\local\\coursestaff::require_staff\(\$modulecontext, 'mod\/interactivevideo:edit'\)/$1require_capability('mod\/interactivevideo:edit', \$modulecontext)/s;
