<?php
require_once 'config.php';
require_once 'vendor/autoload.php';

/**
 * Create PDO (shared) — so index/ajax can use $pdo directly by requiring this file.
 */
try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    logError("Connection failed: " . $e->getMessage());
    die("Connection failed. Check logs for details.");
}

/**
 * Logs an error message to the error log file.
 * @param string $message
 */
function logError($message) {
    if (!is_dir('logs')) { @mkdir('logs', 0777, true); }
    error_log($message . " at " . date('Y-m-d H:i:s') . PHP_EOL, 3, 'logs/error.log');
}

/**
 * Logs a successful action to the post log file.
 * @param string $message
 */
function logSuccess($message) {
    if (!is_dir('logs')) { @mkdir('logs', 0777, true); }
    error_log($message . " at " . date('Y-m-d H:i:s') . PHP_EOL, 3, 'logs/post.log');
}

/**
 * Fetch jobs with optional filters.
 * @param PDO $pdo
 * @param array $filters
 * @return array
 */
function getJobs($pdo, $filters = []) {
    try {
        $query  = "SELECT * FROM offres WHERE 1=1";
        $params = [];

        if (!empty($filters['job_status'])) {
            if (!in_array($filters['job_status'], ['active', 'inactive', 'draft'], true)) {
                throw new Exception("Invalid job_status filter: " . $filters['job_status']);
            }
            $query   .= " AND job_status = ?";
            $params[] = $filters['job_status'];
        }
        if (!empty($filters['date_from'])) {
            $query   .= " AND date_post >= ?";
            $params[] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $query   .= " AND date_post <= ?";
            $params[] = $filters['date_to'];
        }
        if (!empty($filters['profession'])) {
            $query   .= " AND profession = ?";
            $params[] = $filters['profession'];
        }
        if (!empty($filters['region'])) {
            $query   .= " AND region = ?";
            $params[] = $filters['region'];
        }
        if (!empty($filters['status'])) {
            $query   .= " AND status = ?";
            $params[] = $filters['status'];
        }

        $query .= " ORDER BY date_post DESC, id DESC";
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        logError("Failed to fetch jobs: " . $e->getMessage());
        return [];
    }
}

/**
 * Fetch distinct values for dropdowns.
 * @param PDO $pdo
 * @param string $column
 * @return array
 */
function getUniqueValues($pdo, $column) {
    try {
        $valid = ['profession', 'region', 'status'];
        if (!in_array($column, $valid, true)) {
            throw new Exception("Invalid column name: $column");
        }
        $stmt = $pdo->prepare("SELECT DISTINCT `$column` FROM offres WHERE `$column` IS NOT NULL AND `$column` <> '' ORDER BY `$column`");
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Exception $e) {
        logError("Failed to fetch unique values for $column: " . $e->getMessage());
        return [];
    }
}

/**
 * Generate natural job title to avoid spam detection
 * @param array $job
 * @return string
 */
function generateJobTitle($job) {
    $templates = [
        "Hiring: {profession} - {reference}",
        "Job Opportunity: {profession} ({reference})",
        "Position Available: {profession} - Ref: {reference}",
        "We're Hiring: {profession} - Reference: {reference}"
    ];
    
    $template = $templates[array_rand($templates)];
    return str_replace(
        ['{profession}', '{reference}'],
        [htmlspecialchars($job['profession']), htmlspecialchars($job['reference'])],
        $template
    );
}

/**
 * Generate natural job content to avoid spam detection
 * @param array $job
 * @return string
 */
function generateJobContent($job) {
    // Create more natural, varied content to avoid spam detection
    $templates = [
        "We're looking for a {profession} to join our team. ",
        "New opportunity for {profession} position available. ",
        "Join us as a {profession} in our growing company. ",
        "Exciting position for {profession} now open. "
    ];
    
    $intro = str_replace('{profession}', htmlspecialchars($job['profession']), 
              $templates[array_rand($templates)]);
    
    $content = "<h2>" . htmlspecialchars($job['profession']) . " Position</h2>"
             . "<p>" . $intro . "</p>"
             . "<p><strong>Reference ID:</strong> " . htmlspecialchars($job['reference']) . "</p>"
             . "<p><strong>Field/Activity:</strong> " . htmlspecialchars($job['activité']) . "</p>"
             . "<p><strong>Location:</strong> " . htmlspecialchars($job['region']) . "</p>"
             . "<p><strong>Specialization:</strong> " . htmlspecialchars($job['status'] ?? 'not specified') . "</p>"
             . "<p><strong>Available Positions:</strong> " . htmlspecialchars($job['nb_poste']) . "</p>"
             . "<p><strong>Posted Date:</strong> " . htmlspecialchars($job['date_post']) . "</p>"
             . "<div class='job-description'><strong>Description:</strong><br>" 
             . nl2br(htmlspecialchars($job['description'])) . "</div>"
             . "<p class='apply-section'>To apply for this position, please visit our official application page: "
             . "<a href='" . htmlspecialchars($job['link']) . "' class='apply-link'>Apply Now</a></p>"
             . "<p><em>This job posting was automatically generated. Please contact the employer directly for any inquiries.</em></p>";
    
    return $content;
}

/**
 * Post to Blogger and mark job posted.
 * @param Google_Client $client
 * @param string $title
 * @param string $content
 * @param PDO $pdo
 * @param int $jobId
 * @return string
 */
function postToBlogger($client, $title, $content, $pdo, $jobId) {
    global $blogId;

    if (empty($blogId)) {
        logError("Blog ID not configured for job $jobId");
        return "Error: Blog ID not configured.";
    }

    try {
        // First check if job was already posted
        $checkStmt = $pdo->prepare("SELECT posted, blogger_post_id FROM offres WHERE id = ?");
        $checkStmt->execute([$jobId]);
        $job = $checkStmt->fetch();
        
        if ($job && $job['posted']) {
            logError("Job $jobId was already posted (Blogger ID: {$job['blogger_post_id']}) - skipping");
            return "Error: Job was already posted.";
        }

        $blogger = new Google_Service_Blogger($client);
        $post    = new Google_Service_Blogger_Post();
        $post->setTitle($title);
        $post->setContent($content);

        // Insert post immediately
        $result = $blogger->posts->insert($blogId, $post);
        
        // Get the post ID from Blogger to track it
        $bloggerPostId = $result->getId();

        // Update posted status and store Blogger post ID
        $stmt = $pdo->prepare("UPDATE offres SET posted = TRUE, scheduled_time = NULL, blogger_post_id = ? WHERE id = ?");
        $stmt->execute([$bloggerPostId, $jobId]);

        logSuccess("Job $jobId posted successfully with Blogger ID: $bloggerPostId");
        return "Job posted successfully!";
    } catch (Google_Service_Exception $e) {
        $error = json_decode($e->getMessage(), true);
        $message = $error['error']['message'] ?? $e->getMessage();
        logError("Blogger API error for job $jobId: $message");
        return "Error: Failed to post job - $message";
    } catch (Exception $e) {
        logError("Blogger API error for job $jobId: " . $e->getMessage());
        return "Error: Failed to post job. Check logs.";
    }
}

/**
 * Schedule all active + unposted jobs with anti-spam measures.
 * @param PDO $pdo
 * @param Google_Client $client
 * @param DateTime|null $startTime
 * @param int $intervalMinutes
 * @param int $batchSize
 * @return array
 */
function scheduleAllPosts($pdo, $client, $startTime = null, $intervalMinutes = 20, $batchSize = 5) {
    try {
        global $blogId;
        if (empty($blogId)) {
            throw new Exception("Blog ID not configured.");
        }

        // Get unposted jobs but limit to a reasonable number per run
        // Use bindValue with PDO::PARAM_INT to ensure integer binding
        $stmt = $pdo->prepare("SELECT * FROM offres WHERE job_status = 'active' AND posted = FALSE ORDER BY id ASC LIMIT :batchSize");
        $stmt->bindValue(':batchSize', (int)$batchSize, PDO::PARAM_INT);
        $stmt->execute();
        $jobs = $stmt->fetchAll();

        if (empty($jobs)) {
            return ['successCount' => 0, 'message' => 'No active, unposted jobs available to schedule.'];
        }

        $bloggerService = new Google_Service_Blogger($client);
        $successCount   = 0;
        $startTime      = $startTime ?: new DateTime('now', new DateTimeZone('UTC'));
        
        // Add random delay to appear more human (between 1-5 minutes)
        $randomDelay = rand(1, 5);
        $startTime->modify('+' . $randomDelay . ' minutes');

        foreach ($jobs as $index => $job) {
            // Validate job data
            $required = ['profession', 'reference', 'activité', 'region', 'nb_poste', 'date_post', 'description', 'link'];
            $valid = true;
            foreach ($required as $f) {
                if (!isset($job[$f]) || $job[$f] === '') {
                    $valid = false;
                    logError("Job {$job['id']} missing required field: $f");
                }
            }
            if (!filter_var($job['link'], FILTER_VALIDATE_URL)) {
                $valid = false;
                logError("Job {$job['id']} has invalid URL: {$job['link']}");
            }
            if (!$valid) { continue; }

            // Check if this job was already posted (double-check)
            $checkStmt = $pdo->prepare("SELECT posted FROM offres WHERE id = ?");
            $checkStmt->execute([$job['id']]);
            $jobCheck = $checkStmt->fetch();
            
            if ($jobCheck && $jobCheck['posted']) {
                logError("Job {$job['id']} was already posted - skipping");
                continue;
            }

            // Generate content with anti-spam measures
            $title = generateJobTitle($job);
            $content = generateJobContent($job);

            $post = new Google_Service_Blogger_Post();
            $post->setTitle($title);
            $post->setContent($content);

            // Schedule time with varied intervals (not exactly the same)
            $scheduledTime = clone $startTime;
            $interval = $intervalMinutes + rand(-30, 30); // Add some randomness
            $scheduledTime->modify('+' . ($index * $interval) . ' minutes');
            $post->setPublished($scheduledTime->format('c'));

            try {
                // Insert scheduled post
                $bloggerService->posts->insert($blogId, $post, ['isDraft' => false]);

                // Save schedule timestamp in DB
                $stmt = $pdo->prepare("UPDATE offres SET scheduled_time = ? WHERE id = ?");
                $stmt->execute([$scheduledTime->format('Y-m-d H:i:s'), $job['id']]);

                logSuccess("Job {$job['id']} scheduled for {$scheduledTime->format('Y-m-d H:i:s')} UTC");

                $successCount++;
                
                // Add a small delay between API calls to avoid rate limiting
                if ($index < count($jobs) - 1) {
                    sleep(rand(1, 3));
                }
                
            } catch (Exception $e) {
                logError("Failed to schedule job {$job['id']}: " . $e->getMessage());
                continue;
            }
        }

        return ['successCount' => $successCount, 'message' => "Successfully scheduled $successCount job posts."];
    } catch (Google_Service_Exception $e) {
        $error = json_decode($e->getMessage(), true);
        $message = $error['error']['message'] ?? $e->getMessage();
        logError("Failed to schedule posts: $message");
        return ['successCount' => 0, 'message' => "Error: Failed to schedule posts - $message"];
    } catch (Exception $e) {
        logError("Failed to schedule posts: " . $e->getMessage());
        return ['successCount' => 0, 'message' => "Error: Failed to schedule posts. Check logs."];
    }
}

/**
 * Post a single job if active.
 * @param PDO $pdo
 * @param Google_Client $client
 * @param int $jobId
 * @return string
 */
function handleJobPost($pdo, $client, $jobId) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM offres WHERE id = ? AND job_status = 'active'");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch();

        if (!$job) { return "Error: Job not found or not active."; }
        if (!$client->getAccessToken()) { return "Error: No valid access token."; }
        if (!filter_var($job['link'], FILTER_VALIDATE_URL)) {
            logError("Invalid URL for job $jobId: {$job['link']}");
            return "Error: Invalid URL in job data.";
        }

        // Generate content with anti-spam measures
        $title = generateJobTitle($job);
        $content = generateJobContent($job);

        return postToBlogger($client, $title, $content, $pdo, $jobId);
    } catch (Exception $e) {
        logError("Failed to post job $jobId: " . $e->getMessage());
        return "Error: Failed to post job. Check logs.";
    }
}

/**
 * Batch post multiple jobs.
 * @param PDO $pdo
 * @param Google_Client $client
 * @param array $jobIds
 * @return string
 */
function handleBatchPost($pdo, $client, $jobIds) {
    try {
        if (empty($jobIds)) {
            return "Error: No jobs selected for batch posting.";
        }
        if (count($jobIds) > 5) {
            return "Error: Cannot post more than 5 jobs at once.";
        }
        $successCount = 0;
        foreach ($jobIds as $jobId) {
            $res = handleJobPost($pdo, $client, (int)$jobId);
            if (stripos($res, 'successfully') !== false) { $successCount++; }
            // Add delay between posts to avoid rate limiting
            if (next($jobIds)) {
                sleep(rand(2, 5));
            }
        }
        return "Batch post completed: $successCount job(s) posted successfully.";
    } catch (Exception $e) {
        logError("Batch post failed: " . $e->getMessage());
        return "Error: Batch post failed. Check logs.";
    }
}

/**
 * Update job status.
 * @param PDO $pdo
 * @param int $jobId
 * @param string $newStatus
 * @return string
 */
function updateJobStatus($pdo, $jobId, $newStatus) {
    try {
        $valid = ['active', 'inactive', 'draft'];
        if (!in_array($newStatus, $valid, true)) {
            throw new Exception("Invalid job status: $newStatus");
        }

        $stmt = $pdo->prepare("SELECT posted FROM offres WHERE id = ?");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch();
        if (!$job) { throw new Exception("Job not found: $jobId"); }

        if (!empty($job['posted']) && $newStatus === 'draft') {
            return "Error: Cannot change posted job to draft.";
        }

        $stmt = $pdo->prepare("UPDATE offres SET job_status = ? WHERE id = ?");
        $stmt->execute([$newStatus, $jobId]);

        logSuccess("Job $jobId status updated to $newStatus");
        return "Job status updated to " . ucfirst($newStatus) . "!";
    } catch (Exception $e) {
        logError("Failed to update job status for job $jobId: " . $e->getMessage());
        return "Error: Failed to update job status. Check logs.";
    }
}

/**
 * Delete a job.
 * @param PDO $pdo
 * @param int $jobId
 * @return string
 */
function deleteJob($pdo, $jobId) {
    try {
        $stmt = $pdo->prepare("DELETE FROM offres WHERE id = ?");
        $stmt->execute([$jobId]);
        logSuccess("Job $jobId deleted successfully");
        return "Job deleted successfully!";
    } catch (Exception $e) {
        logError("Failed to delete job $jobId: " . $e->getMessage());
        return "Error: Failed to delete job. Check logs.";
    }
}

/**
 * Edit a job.
 * NOTE: incoming $data['activity'] maps to DB column `activité`.
 * @param PDO $pdo
 * @param array $data
 * @return string
 */
function editJob($pdo, $data) {
    try {
        // Normalize keys
        $data = array_map(static function($v){ return is_string($v) ? trim($v) : $v; }, $data);

        $required = ['profession', 'reference', 'activity', 'region', 'nb_poste', 'date_post', 'description', 'link', 'job_id'];
        foreach ($required as $field) {
            if (!isset($data[$field]) || $data[$field] === '') {
                throw new Exception("Missing required field: $field");
            }
        }
        if (!filter_var($data['link'], FILTER_VALIDATE_URL)) {
            throw new Exception("Invalid URL in link field");
        }

        // Validate job_status if provided
        $jobStatus = (isset($data['job_status']) && in_array($data['job_status'], ['active', 'inactive', 'draft'], true))
            ? $data['job_status'] : 'draft';

        $stmt = $pdo->prepare(
            "UPDATE offres
             SET profession = ?, reference = ?, `activité` = ?, region = ?, `status` = ?, nb_poste = ?, date_post = ?, `description` = ?, `link` = ?, job_status = ?
             WHERE id = ?"
        );
        $stmt->execute([
            $data['profession'],
            $data['reference'],
            $data['activity'],
            $data['region'],
            $data['status'],
            (int)$data['nb_poste'],
            $data['date_post'],
            $data['description'],
            $data['link'],
            $jobStatus,
            (int)$data['job_id']
        ]);

        logSuccess("Job {$data['job_id']} updated successfully");
        return "Job updated successfully!";
    } catch (Exception $e) {
        logError("Failed to update job {$data['job_id']}: " . $e->getMessage());
        return "Error: Failed to update job. Check logs.";
    }
}

/**
 * Save as draft.
 * @param PDO $pdo
 * @param int $jobId
 * @return string
 */
function saveDraft($pdo, $jobId) {
    try {
        $stmt = $pdo->prepare("UPDATE offres SET job_status = 'draft', posted = FALSE, scheduled_time = NULL WHERE id = ?");
        $stmt->execute([(int)$jobId]);
        logSuccess("Job $jobId saved as draft");
        return "Job saved as draft!";
    } catch (Exception $e) {
        logError("Failed to save draft for job $jobId: " . $e->getMessage());
        return "Error: Failed to save draft. Check logs.";
    }
}

/**
 * Generate HTML preview.
 * @param PDO $pdo
 * @param int $jobId
 * @return string
 */
function generateJobPreview($pdo, $jobId) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM offres WHERE id = ?");
        $stmt->execute([(int)$jobId]);
        $job = $stmt->fetch();

        if (!$job) { return '<div class="text-center text-red-600 py-6">Job not found.</div>'; }

        $html  = '<div class="space-y-2">';
        $html .= '<h2 class="text-2xl font-bold">'. htmlspecialchars($job['profession']) .' - '. htmlspecialchars($job['reference']) .'</h2>';
        $html .= '<p><strong>Reference:</strong> '. htmlspecialchars($job['reference']) .'</p>';
        $html .= '<p><strong>Activity:</strong> '. htmlspecialchars($job['activité']) .'</p>';
        $html .= '<p><strong>Region:</strong> '. htmlspecialchars($job['region']) .'</p>';
        $html .= '<p><strong>Specialty:</strong> '. htmlspecialchars($job['status'] ?? 'not specified') .'</p>';
        $html .= '<p><strong>Number of Posts:</strong> '. htmlspecialchars($job['nb_poste']) .'</p>';
        $html .= '<p><strong>Date Posted:</strong> '. htmlspecialchars($job['date_post']) .'</p>';
        $html .= '<p><strong>Job Status:</strong> '. htmlspecialchars(ucfirst($job['job_status'])) .'</p>';
        $html .= '<p><strong>Posted:</strong> '. ($job['posted'] ? 'Yes' : 'No') .'</p>';
        if ($job['posted'] && !empty($job['blogger_post_id'])) {
            $html .= '<p><strong>Blogger Post ID:</strong> '. htmlspecialchars($job['blogger_post_id']) .'</p>';
        }
        $html .= '<div class="pt-2"><strong>Description:</strong><br>'. nl2br(htmlspecialchars($job['description'])) .'</div>';
        if (!empty($job['link'])) {
            $html .= '<p class="pt-2"><a class="text-blue-600 underline" href="'. htmlspecialchars($job['link']) .'" target="_blank" rel="noopener">Apply Now</a></p>';
        }
        $html .= '</div>';

        return $html;
    } catch (Exception $e) {
        logError("Failed to generate preview for job $jobId: " . $e->getMessage());
        return '<div class="text-center text-red-600 py-6">Failed to generate preview.</div>';
    }
}