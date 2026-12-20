<?php

namespace Controller\Api;

class Issues extends \Controller\Api
{
    /**
     * Converts an issue into a Redmine API-style multidimensional array
     * This isn't pretty.
     * @param  \Model\Issue\Detail $issue
     */
    protected function _issueMultiArray(\Model\Issue|\Model\Issue\Detail $issue): array
    {
        $casted = $issue->cast();

        // Convert ALL the fields!
        $result = [];
        $result["tracker"] = [
            "id" => $issue->type_id,
            "name" => $issue->type_name
        ];
        $result["status"] = [
            "id" => $issue->status,
            "name" => $issue->status_name
        ];
        $result["priority"] = [
            "id" => $issue->priority_id,
            "name" => $issue->priority_name
        ];
        $result["author"] = [
            "id" => $issue->author_id,
            "name" => $issue->author_name,
            "username" => $issue->author_username,
            "email" => $issue->author_email,
            "task_color" => $issue->author_task_color
        ];
        $result["owner"] = [
            "id" => $issue->owner_id,
            "name" => $issue->owner_name,
            "username" => $issue->owner_username,
            "email" => $issue->owner_email,
            "task_color" => $issue->owner_task_color
        ];
        if (!empty($issue->sprint_id)) {
            $result["sprint"] = [
                "id" => $issue->sprint_id,
                "name" => $issue->sprint_name,
                "start_date" => $issue->sprint_start_date,
                "end_date" => $issue->sprint_end_date
            ];
        }

        // Remove redundant fields
        foreach (array_keys($issue->schema()) as $key) {
            if (preg_match("/(type|status|priority|author|owner|sprint)_.+|has_due_date/", $key)) {
                unset($casted[$key]);
            }
        }

        return array_replace($casted, $result);
    }

    /**
     * Build an SQL filter limiting issues to those the current user may access
     *
     * Mirrors \Model\Issue::allowAccess() for use in list queries.
     */
    protected function _accessFilter(): ?string
    {
        $f3 = \Base::instance();
        $user = $f3->get("user_obj");
        if ($user->role == 'admin') {
            return null;
        }

        $filter = "deleted_date IS NULL";
        if ($access = \Model\Issue::accessFilter($user)) {
            $filter .= " AND " . $access;
        }

        return $filter;
    }

    // Get a list of issues
    public function get(\Base $f3): void
    {
        $issue = new \Model\Issue\Detail();

        // Build filter string
        $filter = [];
        $get = $f3->get("GET");
        $db = $f3->get("db.instance");
        foreach ($issue->fields(false) as $i) {
            if (isset($get[$i])) {
                $filter[] = "`{$i}` = " . $db->quote($get[$i]);
            }
        }

        if ($accessFilter = $this->_accessFilter()) {
            $filter[] = $accessFilter;
        }

        $filter_str = $filter !== [] ? implode(' AND ', $filter) : null;

        // Build options
        $options = [];
        if ($f3->get("GET.order")) {
            // Whitelist allowed columns and sort directions to prevent SQL injection
            $allowedColumns = $issue->fields(false);
            $orderCol = $f3->get("GET.order");
            $ascDesc = strtoupper((string) $f3->get("GET.ascdesc"));
            if (in_array($orderCol, $allowedColumns, true) && in_array($ascDesc, ['ASC', 'DESC', ''], true)) {
                $options["order"] = $orderCol . " " . $ascDesc;
            }
        }

        // Load issues
        $limit = max(1, min((int) ($f3->get("GET.limit") ?: 30), 100));
        $result = $issue->paginate(
            intdiv(max(0, (int) $f3->get("GET.offset")), $limit),
            $limit,
            $filter_str,
            $options
        );

        // Build result objects
        $issues = [];
        foreach ($result["subset"] as $iss) {
            $issues[] = $this->_issueMultiArray($iss);
        }

        // Output response
        $this->_printJson([
            "total_count" => $result["total"],
            "limit" => $result["limit"],
            "issues" => $issues,
            "offset" => $result["pos"] * $result["limit"],
        ]);
    }

    // Create a new issue
    public function post(\Base $f3): void
    {
        if (!$this->_requireLogin(\Model\User::RANK_USER)) {
            return;
        }

        if ($_REQUEST !== []) {
            // By default, use standard HTTP POST fields
            $post = $_REQUEST;
        } else {
            // For Redmine compatibility, also accept a JSON object
            try {
                $post = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
            } catch (\Exception) {
                throw new \Exception("Unable to parse input");
            }

            if (!empty($post["issue"])) {
                $post = $post["issue"];
            }

            // Convert Redmine names to Phproject names
            if (!empty($post["subject"])) {
                $post["name"] = $post["subject"];
            }

            if (!empty($post["parent_issue_id"])) {
                $post["parent_id"] = $post["parent_issue_id"];
            }

            if (!empty($post["tracker_id"])) {
                $post["type_id"] = $post["tracker_id"];
            }

            if (!empty($post["assigned_to_id"])) {
                $post["owner_id"] = $post["assigned_to_id"];
            }

            if (!empty($post["fixed_version_id"])) {
                $post["sprint_id"] = $post["fixed_version_id"];
            }
        }

        // Ensure a status ID is added
        if (!empty($post["status_id"])) {
            $post["status"] = $post["status_id"];
        }

        if (empty($post["status"])) {
            $post["status"] = 1;
        }


        // Verify the required "name" field is passed
        if (empty($post["name"])) {
            $f3->error(400, "The 'name' value is required.");
            return;
        }

        // Verify given values are valid (types, statuses, priorities)
        if (!empty($post["type_id"])) {
            $type = new \Model\Issue\Type();
            $type->loadId($post["type_id"]);
            if (!$type->id) {
                $f3->error(400, "The 'type_id' field is not valid.");
                return;
            }
        }

        if (!empty($post["parent_id"])) {
            $parent = new \Model\Issue();
            $parent->loadId($post["parent_id"]);
            if (!$parent->id || !$parent->allowAccess()) {
                $f3->error(400, "The 'parent_id' field is not valid.");
                return;
            }
        }

        if (!empty($post["status"])) {
            $status = new \Model\Issue\Status();
            $status->loadId($post["status"]);
            if (!$status->id) {
                $f3->error(400, "The 'status' field is not valid.");
                return;
            }
        }

        if (!empty($post["priority_id"])) {
            $priority = new \Model\Issue\Priority();
            $priority->load(["value = ?", is_scalar($post["priority_id"]) ? $post["priority_id"] : null]);
            if (!$priority->id) {
                $f3->error(400, "The 'priority_id' field is not valid.");
                return;
            }
        }

        // Create a new issue based on the data
        $issue = new \Model\Issue();

        // Only admins may create issues on behalf of another user
        $isAdmin = $f3->get("user.role") == 'admin';
        $issue->author_id = $isAdmin && !empty($post["author_id"]) ? $post["author_id"] : $this->_userId;
        $issue->name = trim((string) $post["name"]);
        $issue->type_id = empty($post["type_id"]) ? 1 : $post["type_id"];
        $issue->priority = empty($post["priority"]) ? $f3->get("issue_priority.default") : $post["priority"];
        $issue->status = empty($status) ? 1 : $status->id;

        // Set due date if valid
        if (!empty($post["due_date"]) && preg_match("/^\\d{4}-\\d{1,2}-\\d{1,2}( [0-9:]{8})?\$/", (string) $post["due_date"])) {
            $issue->due_date = $post["due_date"];
        } elseif (!empty($post["due_date"]) && $due_date = strtotime((string) $post["due_date"])) {
            $issue->due_date = date("Y-m-d", $due_date);
        }

        if (!empty($post["description"])) {
            $issue->description = $post["description"];
        }

        if (!empty($post["parent_id"])) {
            $issue->parent_id = $post["parent_id"];
        }

        if (!empty($post["owner_id"])) {
            $issue->owner_id = $post["owner_id"];
        }

        $issue->save();

        $notification = \Helper\Notification::instance();
        $notification->issue_create($issue->id);

        $this->_printJson(["issue" => $issue->cast()]);
    }

    // Update an existing issue
    public function single_put(\Base $f3, array $params): void
    {
        if (!$this->_requireLogin(\Model\User::RANK_USER)) {
            return;
        }

        $issue = new \Model\Issue\Detail();
        $issue->load($params["id"]);

        if (!$issue->id) {
            $f3->error(404);
            return;
        }

        if (!$issue->allowAccess()) {
            $f3->error(403);
            return;
        }

        // Only allow writing real issue columns, excluding sensitive fields
        $baseIssue = new \Model\Issue();
        $baseIssue->load($params["id"]);
        $writableFields = array_diff($baseIssue->fields(false), \Model\Issue::PROTECTED_FIELDS);

        $updated = [];
        $requestData = $f3->get("REQUEST") ?: [];
        if ($f3->get("BODY")) {
            parse_str($f3->get("BODY"), $bodyData);
            $requestData = array_merge($requestData, $bodyData);
        }
        foreach ($requestData as $key => $val) {
            if (is_scalar($val) && in_array($key, $writableFields, true)) {
                $updated[] = $key;
                $baseIssue->set($key, $val);
            }
        }

        // Disallow moving the issue under a parent the user cannot access
        if (in_array("parent_id", $updated, true) && $baseIssue->parent_id) {
            $parent = new \Model\Issue();
            $parent->load($baseIssue->parent_id);
            if (!$parent->id || !$parent->allowAccess()) {
                $f3->error(400, "The 'parent_id' field is not valid.");
                return;
            }
        }

        if ($updated !== []) {
            // Save via the base Issue model to avoid writing to the issue_detail view
            $baseIssue->save();
            // Reload the detail model to reflect saved changes
            $issue->load($params["id"]);
        }

        $this->_printJson(["updated_fields" => $updated, "issue" => $this->_issueMultiArray($issue)]);
    }

    // Get a single issue's details
    public function single_get(\Base $f3, array $params): void
    {
        $issue = new \Model\Issue\Detail();
        $issue->load($params["id"]);
        if (!$issue->id) {
            $f3->error(404);
            return;
        }

        if (!$issue->allowAccess()) {
            $f3->error(403);
            return;
        }

        $this->_printJson(["issue" => $this->_issueMultiArray($issue)]);
    }

    // Delete a single issue
    public function single_delete(\Base $f3, array $params): void
    {
        $issue = new \Model\Issue();
        $issue->load($params["id"]);

        if (!$issue->id) {
            $f3->error(404);
            return;
        }

        $user = $f3->get("user_obj");
        if (!$issue->allowAccess()) {
            $f3->error(403);
            return;
        }

        // Match the web delete permissions
        if ($user->role != "admin" && $user->rank < \Model\User::RANK_MANAGER && $issue->author_id != $user->id) {
            $f3->error(403);
            return;
        }

        $issue->delete();

        $this->_printJson(["deleted" => $params["id"]]);
    }

    // List issue comments
    public function single_comments(\Base $f3, array $params): void
    {
        $issue = new \Model\Issue();
        $issue->load($params["id"]);
        if (!$issue->id) {
            $f3->error(404);
            return;
        }

        if (!$issue->allowAccess()) {
            $f3->error(403);
            return;
        }

        $comment = new \Model\Issue\Comment\Detail();
        $comments = $comment->find(["issue_id = ?", $issue->id], ["order" => "created_date DESC"]);

        $return = [];
        foreach ($comments as $item) {
            $return[] = $item->cast();
        }

        $this->_printJson($return);
    }

    // Add a comment on an issue
    public function single_comments_post(\Base $f3, array $params): void
    {
        $issue = new \Model\Issue();
        $issue->load($params["id"]);
        if (!$issue->id) {
            $f3->error(404);
            return;
        }

        if (!$issue->allowAccess()) {
            $f3->error(403);
            return;
        }

        $data = ["issue_id" => $issue->id, "user_id" => $this->_userId, "text" => $f3->get("POST.text")];
        $comment = \Model\Issue\Comment::create($data);
        $this->_printJson($comment->cast());
    }

    // List issue types
    public function types(\Base $f3): void
    {
        $types = $f3->get("issue_types");
        $return = [];
        foreach ($types as $type) {
            $return[] = $type->cast();
        }

        $this->_printJson($return);
    }

    // List issue tags
    public function tag(): void
    {
        $tag = new \Model\Issue\Tag();
        $tags = $tag->cloud(\Model\Issue::accessFilter(null, 'i'));
        $this->_printJson($tags);
    }

    // List issues by tag
    public function tag_single(\Base $f3, array $params): void
    {
        $tag = new \Model\Issue\Tag();
        $issueIds = $tag->issues($params['tag']);
        $return = [];
        if ($issueIds !== []) {
            $issue = new \Model\Issue\Detail();
            $issues = $issue->find(["id IN (" . implode(",", $issueIds) . ") AND deleted_date IS NULL"]);
            foreach ($issues as $item) {
                if ($item->allowAccess()) {
                    $return[] = $this->_issueMultiArray($item);
                }
            }
        }

        $this->_printJson($return);
    }

    // List sprints
    public function sprints(): void
    {
        $sprint_model = new \Model\Sprint();
        $sprints = $sprint_model->find(["end_date >= ?", $this->now(false)], ["order" => "start_date ASC"]);
        $return = [];
        foreach ($sprints as $sprint) {
            $return[] = $sprint->cast();
        }

        $this->_printJson($return);
    }

    // List past sprints
    public function sprints_old(): void
    {
        $sprint_model = new \Model\Sprint();
        $sprints = $sprint_model->find(["end_date < ?", $this->now(false)], ["order" => "start_date ASC"]);
        $return = [];
        foreach ($sprints as $sprint) {
            $return[] = $sprint->cast();
        }

        $this->_printJson($return);
    }
}
