<?php
// Ensure $tabTasks is defined; fallback to empty array
$tabTasks = $tabTasks ?? [];
?>

<table class="task-table">
    <thead>
        <tr>
            <th>Task Title</th>
            <th>Description</th>
            <th>Status</th>
            <th>Due Date</th>
            <th>Contact</th>
        </tr>
    </thead>
    <tbody>
        <?php if (!empty($tabTasks)): ?>
            <?php foreach ($tabTasks as $task): 
                $contact_name = trim($task['contact_name'] . ' ' . $task['contact_surname']);
                $status_class = strtolower(str_replace(' ', '-', trim($task['status'])));
            ?>
            <tr>
                <td><?php echo htmlspecialchars($task['task_title']); ?></td>
                <td><?php echo htmlspecialchars($task['task_description']); ?></td>
                <td class="status-<?php echo $status_class; ?>"><?php echo htmlspecialchars($task['status']); ?></td>
                <td><?php echo htmlspecialchars($task['due_date']); ?></td>
                <td><?php echo htmlspecialchars($contact_name); ?></td>
            </tr>
            <?php endforeach; ?>
        <?php else: ?>
            <tr>
                <td colspan="5" class="no-tasks">No tasks available.</td>
            </tr>
        <?php endif; ?>
    </tbody>
</table>
