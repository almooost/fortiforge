<?php
declare(strict_types=1);

function performAction(PDO $db, string $path, array $input, string $actor): array
{
    return transactional($db, function () use ($db, $path, $input, $actor): array {
        $action = $input['action'] ?? '';
        if ($path === '/settings') {
            $devices = [];
            $tenants = [];
            if ($action === 'tenant') {
                $id = addTenant($db, $input);
                $message = "Created tenant #$id";
                $tenants = [$id];
            } elseif ($action === 'device') {
                $id = addDevice($db, $input);
                $message = "Created device #$id";
                $devices = [$id];
            } elseif ($action === 'collection') {
                $id = addCollection($db, $input);
                $message = "Created group or tag #$id";
                $devices = selectedIds($input, 'devices');
            } else {
                throw new InvalidArgumentException('Unknown action.');
            }
            $event = recordLog($db, 'audit', $message, $actor);
            attachLogTargets($db, $event['id'], $devices, $tenants);
            return [$event];
        }

        if ($path !== '/schedule') {
            throw new InvalidArgumentException('Unknown action.');
        }
        $draftId = null;
        $devices = [];
        if ($action === 'draft') {
            $draftId = addScheduleDraft($db, $input);
            $message = "Created schedule draft #$draftId";
        } elseif ($action === 'delete') {
            $draftId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($draftId === false) {
                throw new InvalidArgumentException('Invalid draft.');
            }
            $statement = $db->prepare('SELECT id FROM schedule_drafts WHERE id = :id FOR UPDATE');
            $statement->execute(['id' => $draftId]);
            if (!$statement->fetchColumn()) {
                throw new InvalidArgumentException('Draft does not exist.');
            }
            $message = "Deleted schedule draft #$draftId";
        } elseif ($action === 'note') {
            $id = addRunNote($db, $input, $actor);
            $statement = $db->prepare('SELECT device_id FROM schedule_runs WHERE id = :id');
            $statement->execute(['id' => $id]);
            $devices = [(int) $statement->fetchColumn()];
            $message = "Added note to schedule run #$id";
        } else {
            throw new InvalidArgumentException('Unknown action.');
        }

        $events = [];
        foreach (['audit', 'schedule'] as $category) {
            $event = recordLog($db, $category, $message, $actor);
            if ($draftId !== null) {
                attachScheduleTargets($db, $event['id'], $draftId);
            } else {
                attachLogTargets($db, $event['id'], $devices);
            }
            $events[] = $event;
        }
        if ($action === 'delete') {
            $statement = $db->prepare('DELETE FROM schedule_drafts WHERE id = :id');
            $statement->execute(['id' => $draftId]);
        }
        return $events;
    });
}
