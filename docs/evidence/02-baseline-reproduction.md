# Baseline reproduction (broken handler)

Run on the local Docker stack: Horizon worker → `RefreshProfileJob` → fake upstream (`/fake-upstream/users/{username}`),
account `alpha`, profile `incident-creator` with a last valid likes value of 120,000.
Upstream behaviour was switched with `php artisan fake-upstream:scenario alpha …`.

| Case | Upstream response | Stored likes | `last_refreshed_at` | `raw` | Horizon status | Worker time |
|---|---|---|---|---|---|---|
| 1 | old format, `likes: 120000`, `revision: 10` | 120,000 ✅ | updated | full payload | completed | 0.08 s |
| 2 | new format, `profile: { likes: 121000 }`, `revision: 11` | **0** ❌ | updated (counted as success) | new payload | completed | 0.07 s |
| 3 | HTTP 429, no `Retry-After` | **0** ❌ | updated (counted as success) | **`[]`** ❌ | completed | **4.10 s** (3 tries, 2 s sleeps in the worker) |
| 4 | HTTP 500, empty body | **0** ❌ | updated (counted as success) | **`[]`** ❌ | completed | **4.10 s** |
| 5 | rev 11 then a late rev 10 | 120,000 (older data wins) ❌ | updated | older payload | completed | — (Pest test only) |

Every case logs `Profile refreshed` at INFO and every Horizon job is `completed`, so neither the queue nor the
log shows the data loss. Cases 3 and 4 also hold a worker for ~4 s per job while sleeping between retries,
which is how one rate-limited account delays the others.

## Raw output

```

### 0. Seeded state (last valid likes 120,000)
+------------------+--------+---------------------+------+
| username         | likes  | last_refreshed_at   | raw  |
+------------------+--------+---------------------+------+
| incident-creator | 120000 | 2026-12-17 09:05:55 | NULL |
+------------------+--------+---------------------+------+

### 1. Upstream still on the old format (likes 120000, revision 10)
Queued incident-creator
+------------------+--------+---------------------+--------------------------------------------------------------+
| username         | likes  | last_refreshed_at   | raw                                                          |
+------------------+--------+---------------------+--------------------------------------------------------------+
| incident-creator | 120000 | 2026-12-18 09:06:23 | {"id": 900001, "name": "Incident Creator", "about": "The pro |
+------------------+--------+---------------------+--------------------------------------------------------------+

### 2. Upstream switches to the profile format (profile.likes 121000, revision 11)
Queued incident-creator
+------------------+-------+---------------------+--------------------------------------------------------------+
| username         | likes | last_refreshed_at   | raw                                                          |
+------------------+-------+---------------------+--------------------------------------------------------------+
| incident-creator |     0 | 2026-12-18 09:06:26 | {"profile": {"id": 900001, "name": "Incident Creator", "abou |
+------------------+-------+---------------------+--------------------------------------------------------------+

### 3. 429 without Retry-After (likes reset to 120000 first)
Queued incident-creator
+------------------+-------+---------------------+------+
| username         | likes | last_refreshed_at   | raw  |
+------------------+-------+---------------------+------+
| incident-creator |     0 | 2026-12-18 09:06:36 | []   |
+------------------+-------+---------------------+------+

### 4. 500 with an empty body (likes reset to 120000 first)
Queued incident-creator
+------------------+-------+---------------------+------+
| username         | likes | last_refreshed_at   | raw  |
+------------------+-------+---------------------+------+
| incident-creator |     0 | 2026-12-18 09:06:45 | []   |
+------------------+-------+---------------------+------+

### Application log (storage/logs/laravel.log)
[2026-12-18 09:06:23] local.INFO: Profile refreshed {"profile_id":1,"likes":120000} 
[2026-12-18 09:06:26] local.INFO: Profile refreshed {"profile_id":1,"likes":0} 
[2026-12-18 09:06:36] local.INFO: Profile refreshed {"profile_id":1,"likes":0} 
[2026-12-18 09:06:45] local.INFO: Profile refreshed {"profile_id":1,"likes":0} 


### Horizon recent jobs (oldest first)
completed  App\Jobs\RefreshProfileJob reserved->completed  0.08s
completed  App\Jobs\RefreshProfileJob reserved->completed  0.07s
completed  App\Jobs\RefreshProfileJob reserved->completed  4.10s
completed  App\Jobs\RefreshProfileJob reserved->completed  4.10s
```
