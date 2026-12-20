<?php

namespace Controller\Issues;

class Project extends \Controller
{
    protected bool|int $_userId;

    /**
     * Require login on new
     */
    public function __construct()
    {
        $this->_userId = $this->_requireLogin();
    }

    /**
     * GET /issues/project/@id
     * Project Overview action
     *
     * @param  \Base $f3
     */
    public function overview($f3, array $params): void
    {
        // Load issue
        $project = new \Model\Issue\Detail();
        $project->load($params["id"]);
        if (!$project->id || !$project->allowAccess()) {
            $f3->error(404);
            return;
        }

        $f3->set("stats", $project->projectStats());


        // Find all nested issues
        $model = new \Model\Issue\Detail();
        $parentMap = [];
        $parents = [$project->id];
        $seen = [$project->id => true];
        do {
            $pStr = implode(',', array_map('intval', $parents));
            $level = $model->find(["parent_id IN ({$pStr}) AND deleted_date IS NULL"]);
            if (!$level) {
                break;
            }

            $parents = [];
            foreach ($level as $row) {
                // Skip already-visited rows (parent cycles) and issues the user may not see
                if (isset($seen[$row->id]) || !\Model\Issue::allowAccessRow($row->cast())) {
                    continue;
                }
                $seen[$row->id] = true;
                $parentMap[$row->parent_id][] = $row;
                $parents[] = $row->id;
            }
        } while ($parents);

        /**
         * Helper function for recursive tree rendering
         * @param   \Model\Issue $issue
         * @param   int          $level
         * @param   callable $renderTree This function, required for recursive calls
         */
        $renderTree = function (\Model\Issue &$issue, $level = 0) use ($parentMap, &$renderTree): void {
            if ($issue->id) {
                $f3 = \Base::instance();
                $children = $parentMap[$issue->id] ?? [];
                $hive = [
                    "issue" => $issue,
                    "children" => $children,
                    "dict" => $f3->get("dict"),
                    "BASE" => $f3->get("BASE"),
                    "level" => $level,
                    "issue_type" => $f3->get("issue_type")
                ];
                echo \Helper\View::instance()->render("issues/project/tree-item.html", "text/html", $hive);
                foreach ($children as $item) {
                    $renderTree($item, $level + 1);
                }
            }
        };
        $f3->set("renderTree", $renderTree);


        // Render view
        $f3->set("project", $project);
        $f3->set("title", $project->type_name . " #" . $project->id  . ": " . $project->name . " - " . $f3->get("dict.project_overview"));
        $this->_render("issues/project.html");
    }

    /**
     * GET /issues/project/@id/files
     * Get the file list for a project
     *
     * @param  \Base $f3
     */
    public function files($f3, array $params): void
    {
        // Load issue
        $project = new \Model\Issue();
        $project->load($params["id"]);
        if (!$project->id || !$project->allowAccess()) {
            $f3->error(404);
            return;
        }

        // Limit the listing to descendant issues the user is allowed to access
        $descendantStr = implode(',', array_map(intval(...), $project->descendantIds()));
        $issue = new \Model\Issue();
        $issueIds = [];
        foreach ($issue->find("id IN ({$descendantStr}) AND deleted_date IS NULL") as $descendant) {
            if ($descendant->allowAccess()) {
                $issueIds[] = $descendant->id;
            }
        }

        if ($issueIds === []) {
            $f3->set("files", []);
            $this->_render('issues/project/files.html');
            return;
        }

        $files = new \Model\Issue\File\Detail();
        $idStr = implode(',', $issueIds);

        $f3->set("files", $files->find("issue_id IN ({$idStr}) AND deleted_date IS NULL"));
        $this->_render('issues/project/files.html');
    }
}
