<?php
session_start();
require_once 'vendor/autoload.php';
require_once 'config.php';
require_once 'functions.php';

// ---------------------------
// Google API Client Setup
// ---------------------------
$client = new Google_Client();
$client->setApplicationName('Job Poster');
$client->setScopes(Google_Service_Blogger::BLOGGER);
$client->setAuthConfig('client_secret.json');
$client->setAccessType('offline');
$client->setRedirectUri('http://localhost/job-poster/oauth2callback.php');

if (isset($_SESSION['access_token']) && $_SESSION['access_token']) {
    $client->setAccessToken($_SESSION['access_token']);
} else {
    $authUrl = $client->createAuthUrl();
}

// Handle disconnection
if (isset($_POST['disconnect'])) {
    unset($_SESSION['access_token']);
    $client->revokeToken();
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// ---------------------------
// AJAX Endpoints (Preview/Edit)
// ---------------------------
if (isset($_GET['ajax']) && $_GET['ajax'] == '1') {
    header('X-Content-Type-Options: nosniff');
    if ($_GET['action'] === 'preview' && isset($_GET['job_id'])) {
        header('Content-Type: text/html; charset=UTF-8');
        echo generateJobPreview($pdo, (int)$_GET['job_id']);
        exit;
    }

    if ($_GET['action'] === 'edit_job' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=UTF-8');

        $payload = $_POST;
        if (isset($payload['activity'])) {
            $payload['activity'] = trim($payload['activity']);
        }

        // Required id
        if (empty($payload['job_id']) && !empty($payload['id'])) {
            $payload['job_id'] = $payload['id'];
        }

        $msg = editJob($pdo, $payload);
        $ok = stripos($msg, 'success') !== false;
        echo json_encode(['success' => $ok, 'message' => $msg]);
        exit;
    }

    // Unknown AJAX action
    http_response_code(400);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'message' => 'Invalid AJAX request']);
    exit;
}

// ---------------------------
// Filters (GET)
// ---------------------------
$filters = [
    'date_from'  => $_GET['date_from'] ?? '',
    'date_to'    => $_GET['date_to'] ?? '',
    'profession' => $_GET['profession'] ?? '',
    'region'     => $_GET['region'] ?? '',
    'status'     => $_GET['status'] ?? '',
    'job_status' => $_GET['job_status'] ?? 'active'
];

// Dropdown data
$professions = getUniqueValues($pdo, 'profession');
$regions     = getUniqueValues($pdo, 'region');
$statuses    = getUniqueValues($pdo, 'status');

// ---------------------------
// Handle non-AJAX actions (POST)
// ---------------------------
$notification = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['post_job'])) {
        $notification = handleJobPost($pdo, $client, (int)$_POST['job_id']);
    } elseif (isset($_POST['update_status'])) {
        $notification = updateJobStatus($pdo, (int)$_POST['job_id'], $_POST['job_status']);
    } elseif (isset($_POST['batch_post'])) {
        $notification = handleBatchPost($pdo, $client, $_POST['job_ids'] ?? []);
    } elseif (isset($_POST['delete_job'])) {
        $notification = deleteJob($pdo, (int)$_POST['job_id']);
    } elseif (isset($_POST['save_draft'])) {
        $notification = saveDraft($pdo, (int)$_POST['job_id']);
    } elseif (isset($_POST['schedule_posts'])) {
        $result = scheduleAllPosts($pdo, $client);
        $notification = $result['message'];
    }
}

// Fetch jobs with filters
$jobs = getJobs($pdo, $filters);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0"/>
  <title>Job Poster Admin Dashboard</title>
  <link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
  <style>
    /* Scrollbars for modal inner content */
    .modal-content::-webkit-scrollbar { width: 8px; }
    .modal-content::-webkit-scrollbar-track { background: #f1f1f1; }
    .modal-content::-webkit-scrollbar-thumb { background: #888; border-radius: 4px; }
    .modal-content::-webkit-scrollbar-thumb:hover { background: #555; }

    /* Horizontal table scroll */
    .table-container { overflow-x: auto; }

    /* Generic modal styles */
    .modal-overlay { position: fixed; inset: 0; background-color: rgba(0,0,0,0.5); display: none; align-items: center; justify-content: center; z-index: 50; }
    .modal-overlay.active { display: flex; }
    .modal-card { background: white; border-radius: 0.75rem; width: 95%; max-width: 900px; box-shadow: 0 10px 25px rgba(0,0,0,0.1); position: relative; }
    .modal-header { padding: 1rem 1.25rem; border-bottom: 1px solid #E5E7EB; display:flex; align-items:center; justify-content:space-between;}
    .modal-body { padding: 1rem 1.25rem; }
    .modal-close { position:absolute; top: 0.5rem; right: 0.75rem; font-size: 1.5rem; color:#6B7280; cursor:pointer; }
    /* Scrollable body for tall content */
    .modal-scroll { max-height: 75vh; overflow-y: auto; }
  </style>
  <script>
    // Simple modal controller
    function openModal(id) { document.getElementById(id).classList.add('active'); }
    function closeModal(id) { document.getElementById(id).classList.remove('active'); }

    // Select all checkboxes
    function toggleSelectAll() {
      const checkboxes = document.querySelectorAll('.job-checkbox');
      const selectAll  = document.getElementById('select-all');
      checkboxes.forEach(cb => cb.checked = selectAll.checked);
    }

    // Preview modal loader
    async function previewJob(jobId) {
      const content = document.getElementById('preview-content');
      content.innerHTML = '<div class="text-center text-gray-500 py-6">Loading preview...</div>';
      openModal('preview-modal');
      try {
        const res = await fetch(`index.php?ajax=1&action=preview&job_id=${jobId}`, { credentials: 'same-origin' });
        const html = await res.text();
        content.innerHTML = html || '<div class="text-center text-red-600 py-6">No preview available.</div>';
      } catch (e) {
        content.innerHTML = '<div class="text-center text-red-600 py-6">Failed to load preview.</div>';
      }
    }

    // Edit modal open with job data
    function showEditForm(job) {
      // Populate inputs
      document.getElementById('edit-job-id').value = job.id;
      document.getElementById('edit-profession').value = job.profession || '';
      document.getElementById('edit-reference').value = job.reference || '';
      document.getElementById('edit-activity').value = job['activité'] || job.activity || '';
      document.getElementById('edit-region').value = job.region || '';
      document.getElementById('edit-status').value = job.status || '';
      document.getElementById('edit-nb_poste').value = job.nb_poste || '';
      document.getElementById('edit-date_post').value = job.date_post || '';
      document.getElementById('edit-description').value = job.description || '';
      document.getElementById('edit-link').value = job.link || '';
      document.getElementById('edit-job_status').value = job.job_status || 'draft';

      openModal('edit-modal');
    }

    // Edit form submit via AJAX
    async function submitEditForm(e) {
      e.preventDefault();
      const form = e.target;
      const formData = new FormData(form);

      // Ensure backend expects activity -> "activité"
      if (!formData.get('activity') && formData.get('edit-activity')) {
        formData.set('activity', formData.get('edit-activity'));
      }

      try {
        const res = await fetch('index.php?ajax=1&action=edit_job', { method: 'POST', body: formData, credentials: 'same-origin' });
        const data = await res.json();
        if (data.success) {
          alert('Job updated successfully!');
          location.reload();
        } else {
          alert(data.message || 'Failed to update job.');
        }
      } catch (err) {
        alert('Unexpected error while updating the job.');
      }
    }

    function confirmStatusChange(status) {
      return confirm(`Are you sure you want to change the job status to ${status}?`);
    }
    function confirmScheduleAll() {
      return confirm('Are you sure you want to schedule all active, unposted jobs?');
    }
  </script>
</head>
<body class="bg-gray-100 font-sans">
  <div class="container mx-auto p-6">
    <div class="flex justify-between items-center mb-6">
      <h1 class="text-3xl font-bold text-gray-800">Job Poster Admin Dashboard</h1>
      <?php if (isset($_SESSION['access_token'])): ?>
        <form method="post">
          <button type="submit" name="disconnect" class="bg-red-500 hover:bg-red-600 text-white font-bold py-2 px-4 rounded">
            Disconnect from Google
          </button>
        </form>
      <?php endif; ?>
    </div>

    <?php if (!empty($notification)): ?>
      <div class="bg-green-100 border-l-4 border-green-500 text-green-700 p-4 mb-6" role="alert">
        <?php echo htmlspecialchars($notification); ?>
      </div>
    <?php endif; ?>

    <?php if (!isset($_SESSION['access_token'])): ?>
      <a href="<?php echo $authUrl; ?>" class="bg-blue-500 hover:bg-blue-600 text-white font-bold py-2 px-4 rounded">
        Authorize with Google
      </a>
    <?php else: ?>
      <!-- Filters -->
      <div class="mb-6 bg-white shadow-md rounded-lg p-6">
        <h2 class="text-xl font-bold mb-4">Filter Jobs</h2>
        <form method="get" class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <div>
            <label class="block text-sm font-medium text-gray-700">Date From</label>
            <input type="date" name="date_from" value="<?php echo htmlspecialchars($filters['date_from']); ?>" class="mt-1 block w-full border rounded p-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Date To</label>
            <input type="date" name="date_to" value="<?php echo htmlspecialchars($filters['date_to']); ?>" class="mt-1 block w-full border rounded p-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Profession</label>
            <select name="profession" class="mt-1 block w-full border rounded p-2 text-sm">
              <option value="">All</option>
              <?php foreach ($professions as $profession): ?>
                <option value="<?php echo htmlspecialchars($profession); ?>" <?php echo $filters['profession'] === $profession ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($profession); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Region</label>
            <select name="region" class="mt-1 block w-full border rounded p-2 text-sm">
              <option value="">All</option>
              <?php foreach ($regions as $region): ?>
                <option value="<?php echo htmlspecialchars($region); ?>" <?php echo $filters['region'] === $region ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($region); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Specialty</label>
            <select name="status" class="mt-1 block w-full border rounded p-2 text-sm">
              <option value="">All</option>
              <?php foreach ($statuses as $status): ?>
                <option value="<?php echo htmlspecialchars($status); ?>" <?php echo $filters['status'] === $status ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($status); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Job Status</label>
            <select name="job_status" class="mt-1 block w-full border rounded p-2 text-sm">
              <option value="active"   <?php echo $filters['job_status'] === 'active'   ? 'selected' : ''; ?>>Active</option>
              <option value="inactive" <?php echo $filters['job_status'] === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
              <option value="draft"    <?php echo $filters['job_status'] === 'draft'    ? 'selected' : ''; ?>>Draft</option>
            </select>
          </div>
          <div class="flex items-end">
            <button type="submit" class="bg-blue-500 hover:bg-blue-600 text-white font-bold py-2 px-4 rounded text-sm">
              Apply Filters
            </button>
          </div>
        </form>
      </div>

      <!-- Actions -->
      <div class="mb-6 flex space-x-4">
        <form method="post">
          <button type="submit" name="schedule_posts" onclick="return confirmScheduleAll()" class="bg-green-500 hover:bg-green-600 text-white font-bold py-2 px-4 rounded text-sm">
            Schedule All Posts
          </button>
        </form>
        <button onclick="document.getElementById('batch-post-form').submit()" class="bg-purple-500 hover:bg-purple-600 text-white font-bold py-2 px-4 rounded text-sm">
          Post All Active Jobs
        </button>
      </div>

      <!-- Jobs Table -->
      <div class="table-container">
        <div class="bg-white shadow-md rounded-lg overflow-hidden">
          <table class="min-w-full divide-y divide-gray-200">
            <thead class="bg-gray-50">
              <tr>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                  <input type="checkbox" id="select-all" onclick="toggleSelectAll()">
                </th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Profession</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Activity</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Region</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Specialty</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Posts</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Job Status</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Posted</th>
                <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
              </tr>
            </thead>
            <tbody class="bg-white divide-y divide-gray-200">
              <form id="batch-post-form" method="post">
                <input type="hidden" name="batch_post" value="1">
                <?php foreach ($jobs as $job): ?>
                  <tr>
                    <td class="px-4 py-2 text-sm">
                      <input type="checkbox" name="job_ids[]" value="<?php echo $job['id']; ?>" class="job-checkbox">
                    </td>
                    <td class="px-4 py-2 text-sm"><?php echo htmlspecialchars($job['profession']); ?></td>
                    <td class="px-4 py-2 text-sm"><?php echo htmlspecialchars($job['activité']); ?></td>
                    <td class="px-4 py-2 text-sm"><?php echo htmlspecialchars($job['region']); ?></td>
                    <td class="px-4 py-2 text-sm"><?php echo htmlspecialchars($job['status']); ?></td>
                    <td class="px-4 py-2 text-sm"><?php echo htmlspecialchars($job['nb_poste']); ?></td>
                    <td class="px-4 py-2 text-sm"><?php echo htmlspecialchars($job['date_post']); ?></td>
                    <td class="px-4 py-2 text-sm">
                      <span class="inline-block px-2 py-1 text-xs font-semibold rounded-full
                        <?php echo $job['job_status'] === 'active' ? 'bg-green-200 text-green-800' :
                            ($job['job_status'] === 'inactive' ? 'bg-red-200 text-red-800' : 'bg-yellow-200 text-yellow-800'); ?>">
                        <?php echo ucfirst($job['job_status']); ?>
                      </span>
                    </td>
                    <td class="px-4 py-2 text-sm"><?php echo !empty($job['posted']) ? 'Yes' : 'No'; ?></td>
                    <td class="px-4 py-2 text-sm">
                      <div class="flex flex-wrap gap-1 items-center">
                        <!-- Preview (AJAX modal) -->
                        <button type="button"
                                onclick="previewJob(<?php echo (int)$job['id']; ?>)"
                                class="bg-blue-500 hover:bg-blue-600 text-white font-bold py-1 px-2 rounded text-xs">
                          Preview
                        </button>

                        <!-- Post -->
                        <form method="post" class="inline">
                          <input type="hidden" name="job_id" value="<?php echo $job['id']; ?>">
                          <button type="submit" name="post_job"
                                  <?php echo $job['posted'] || $job['job_status'] === 'draft' ? 'disabled' : ''; ?>
                                  class="bg-green-500 hover:bg-green-600 text-white font-bold py-1 px-2 rounded text-xs disabled:opacity-50">
                            Post
                          </button>
                        </form>

                        <!-- Save as Draft -->
                        <form method="post" class="inline">
                          <input type="hidden" name="job_id" value="<?php echo $job['id']; ?>">
                          <button type="submit" name="save_draft"
                                  class="bg-yellow-500 hover:bg-yellow-600 text-white font-bold py-1 px-2 rounded text-xs">
                            Save as Draft
                          </button>
                        </form>

                        <!-- Edit (opens modal) -->
                        <button type="button"
                                onclick="showEditForm(<?php echo htmlspecialchars(json_encode($job)); ?>)"
                                class="bg-yellow-500 hover:bg-yellow-600 text-white font-bold py-1 px-2 rounded text-xs">
                          Edit
                        </button>

                        <!-- Delete -->
                        <form method="post" class="inline" onsubmit="return confirm('Are you sure you want to delete this job?')">
                          <input type="hidden" name="job_id" value="<?php echo $job['id']; ?>">
                          <button type="submit" name="delete_job"
                                  class="bg-red-500 hover:bg-red-600 text-white font-bold py-1 px-2 rounded text-xs">
                            Delete
                          </button>
                        </form>

                        <!-- Status dropdown (auto submit) -->
                        <form method="post" class="inline-flex items-center">
                          <input type="hidden" name="job_id" value="<?php echo $job['id']; ?>">
                          <input type="hidden" name="update_status" value="1">
                          <select name="job_status"
                                  onchange="if(confirmStatusChange(this.value)) { this.form.submit(); }"
                                  class="border rounded p-1 text-xs">
                            <option value="active"   <?php echo $job['job_status'] === 'active' ? 'selected' : ''; ?>>Active</option>
                            <option value="inactive" <?php echo $job['job_status'] === 'inactive' ? 'selected' : ''; ?>>Inactive</option>
                            <option value="draft"    <?php echo $job['job_status'] === 'draft' ? 'selected' : ''; ?>>Draft</option>
                          </select>
                        </form>
                      </div>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </form>
            </tbody>
          </table>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <!-- Preview Modal -->
  <div id="preview-modal" class="modal-overlay">
    <div class="modal-card">
      <div class="modal-header">
        <h2 class="text-xl font-bold">Post Preview</h2>
        <button class="modal-close" onclick="closeModal('preview-modal')">&times;</button>
      </div>
      <div class="modal-body modal-scroll modal-content">
        <div id="preview-content" class="prose max-w-none"></div>
      </div>
      <div class="p-3 border-t border-gray-200 flex justify-end">
        <button class="bg-gray-500 hover:bg-gray-600 text-white font-bold py-2 px-4 rounded text-sm"
                onclick="closeModal('preview-modal')">
          Close
        </button>
      </div>
    </div>
  </div>

  <!-- Edit Job Modal -->
  <div id="edit-modal" class="modal-overlay">
    <div class="modal-card">
      <div class="modal-header">
        <h2 class="text-xl font-bold">Edit Job</h2>
        <button class="modal-close" onclick="closeModal('edit-modal')">&times;</button>
      </div>
      <form class="modal-body modal-scroll modal-content" onsubmit="submitEditForm(event)">
        <input type="hidden" name="job_id" id="edit-job-id">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <div>
            <label class="block text-sm font-medium text-gray-700">Profession</label>
            <input type="text" name="profession" id="edit-profession" class="mt-1 block w-full border rounded p-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Reference</label>
            <input type="text" name="reference" id="edit-reference" class="mt-1 block w-full border rounded p-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Activity</label>
            <input type="text" name="activity" id="edit-activity" class="mt-1 block w-full border rounded p-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Region</label>
            <input type="text" name="region" id="edit-region" class="mt-1 block w-full border rounded p-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Specialty</label>
            <input type="text" name="status" id="edit-status" class="mt-1 block w-full border rounded p-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Number of Posts</label>
            <input type="number" name="nb_poste" id="edit-nb_poste" class="mt-1 block w-full border rounded p-2 text-sm">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700">Date Posted</label>
            <input type="date" name="date_post" id="edit-date_post" class="mt-1 block w-full border rounded p-2 text-sm">
          </div>
          <div class="md:col-span-2">
            <label class="block text-sm font-medium text-gray-700">Description</label>
            <textarea name="description" id="edit-description" class="mt-1 block w-full border rounded p-2 h-32 text-sm"></textarea>
          </div>
          <div class="md:col-span-2">
            <label class="block text-sm font-medium text-gray-700">Link</label>
            <input type="url" name="link" id="edit-link" class="mt-1 block w-full border rounded p-2 text-sm">
          </div>
          <div class="md:col-span-2">
            <label class="block text-sm font-medium text-gray-700">Job Status</label>
            <select name="job_status" id="edit-job_status" class="mt-1 block w-full border rounded p-2 text-sm">
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
              <option value="draft">Draft</option>
            </select>
          </div>
        </div>
        <div class="pt-4 flex justify-end space-x-2">
          <button type="button" onclick="closeModal('edit-modal')" class="bg-gray-500 hover:bg-gray-600 text-white font-bold py-2 px-4 rounded text-sm">Cancel</button>
          <button type="submit" class="bg-blue-500 hover:bg-blue-600 text-white font-bold py-2 px-4 rounded text-sm">Save Changes</button>
        </div>
      </form>
    </div>
  </div>
</body>
</html>
