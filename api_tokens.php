<?php
$pageTitle = 'API Tokens';
require_once 'config.php';
require_once 'functions.php';
require_once 'header.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$userId = $_SESSION['user_id'];

// Get accounts for dropdown
$accountsStmt = $pdo->prepare("SELECT * FROM cloudflare_credentials WHERE user_id = ? ORDER BY email");
$accountsStmt->execute([$userId]);
$accounts = $accountsStmt->fetchAll();

// Get existing tokens
$tokensStmt = $pdo->prepare("
    SELECT t.*, cc.email as account_email 
    FROM cloudflare_api_tokens t
    JOIN cloudflare_credentials cc ON t.account_id = cc.id
    WHERE t.user_id = ?
    ORDER BY t.created_at DESC
");
$tokensStmt->execute([$userId]);
$tokens = $tokensStmt->fetchAll();

include 'sidebar.php';
?>

<div class="content">
    <!-- Header -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="fw-bold mb-1"><i class="fas fa-key me-2"></i>API Tokens</h2>
            <p class="text-muted mb-0">Управление API токенами для Cloudflare аккаунтов</p>
        </div>
        <div class="d-flex gap-2">
            <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#addTokenModal">
                <i class="fas fa-plus me-2"></i>Добавить токен
            </button>
            <button class="btn btn-outline-secondary" onclick="exportTokens()">
                <i class="fas fa-download me-2"></i>Экспорт
            </button>
        </div>
    </div>

    <!-- Info Card -->
    <div class="card mb-4 border-info">
        <div class="card-body">
            <div class="row">
                <div class="col-md-6">
                    <h6 class="text-info"><i class="fas fa-info-circle me-2"></i>О API токенах</h6>
                    <p class="small mb-0">
                        API токены - это современный способ аутентификации в Cloudflare.
                        Они более безопасны, чем Global API Keys, и позволяют точно настроить разрешения.
                    </p>
                </div>
                <div class="col-md-6">
                    <h6 class="text-info"><i class="fas fa-link me-2"></i>Создание токена</h6>
                    <p class="small mb-0">
                        <a href="https://dash.cloudflare.com/profile/api-tokens" target="_blank" class="text-decoration-none">
                            Создайте API токен в Cloudflare Dashboard →
                        </a>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- Statistics -->
    <div class="row mb-4">
        <div class="col-md-4">
            <div class="stat-card bg-gradient-primary">
                <div class="icon"><i class="fas fa-key"></i></div>
                <div class="info">
                    <h3><?php echo count($tokens); ?></h3>
                    <p>Всего токенов</p>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card bg-gradient-success">
                <div class="icon"><i class="fas fa-user"></i></div>
                <div class="info">
                    <h3><?php echo count($accounts); ?></h3>
                    <p>Аккаунтов</p>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card bg-gradient-info">
                <div class="icon"><i class="fas fa-tag"></i></div>
                <div class="info">
                    <h3><?php echo count(array_unique(array_column($tokens, 'tag'))); ?></h3>
                    <p>Уникальных тегов</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Tokens List -->
    <div class="card">
        <div class="card-header">
            <h5 class="mb-0"><i class="fas fa-list me-2"></i>Список токенов</h5>
        </div>
        <div class="card-body p-0">
            <?php if (empty($tokens)): ?>
                <div class="p-5 text-center text-muted">
                    <i class="fas fa-key fa-3x mb-3 opacity-50"></i>
                    <p class="mb-0">У вас пока нет сохраненных API токенов</p>
                    <button class="btn btn-primary mt-3" data-bs-toggle="modal" data-bs-target="#addTokenModal">
                        <i class="fas fa-plus me-2"></i>Добавить первый токен
                    </button>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="bg-light">
                            <tr>
                                <th>Название</th>
                                <th>Аккаунт</th>
                                <th>Тег</th>
                                <th>Токен</th>
                                <th>Дата создания</th>
                                <th class="text-end">Действия</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tokens as $token): ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold"><?php echo htmlspecialchars($token['name']); ?></div>
                                    </td>
                                    <td>
                                        <code class="small"><?php echo htmlspecialchars($token['account_email']); ?></code>
                                    </td>
                                    <td>
                                        <?php if ($token['tag']): ?>
                                            <span class="badge bg-secondary"><?php echo htmlspecialchars($token['tag']); ?></span>
                                        <?php else: ?>
                                            <span class="text-muted">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex align-items-center gap-2">
                                            <code class="small text-truncate" style="max-width: 200px;" id="token-<?php echo $token['id']; ?>">
                                                <?php echo substr($token['token'], 0, 20); ?>...
                                            </code>
                                            <button class="btn btn-sm btn-outline-secondary" onclick="copyToken('<?php echo htmlspecialchars($token['token'], ENT_QUOTES); ?>')">
                                                <i class="fas fa-copy"></i>
                                            </button>
                                        </div>
                                    </td>
                                    <td>
                                        <small class="text-muted">
                                            <?php echo date('d.m.Y H:i', strtotime($token['created_at'])); ?>
                                        </small>
                                    </td>
                                    <td class="text-end">
                                        <button class="btn btn-sm btn-outline-danger" onclick="deleteToken(<?php echo $token['id']; ?>, '<?php echo htmlspecialchars($token['name'], ENT_QUOTES); ?>')">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Add Token Modal -->
<div class="modal fade" id="addTokenModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fas fa-plus me-2"></i>Добавить API Token</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <form id="addTokenForm">
                    <div class="mb-3">
                        <label class="form-label">Аккаунт Cloudflare</label>
                        <select name="account_id" class="form-select" required>
                            <option value="">-- Выберите аккаунт --</option>
                            <?php foreach ($accounts as $account): ?>
                                <option value="<?php echo $account['id']; ?>">
                                    <?php echo htmlspecialchars($account['email']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Название токена</label>
                        <input type="text" name="name" class="form-control" placeholder="Мой API токен" required>
                        <div class="form-text">Краткое описание для идентификации</div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">API Token</label>
                        <textarea name="token" class="form-control" rows="3" placeholder="Вставьте токен из Cloudflare" required></textarea>
                        <div class="form-text">
                            <a href="https://dash.cloudflare.com/profile/api-tokens" target="_blank">
                                Создать токен в Cloudflare →
                            </a>
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Тег (опционально)</label>
                        <input type="text" name="tag" class="form-control" placeholder="production, testing, etc.">
                        <div class="form-text">Для группировки и фильтрации токенов</div>
                    </div>
                    
                    <div class="d-grid">
                        <button type="submit" class="btn btn-success">
                            <i class="fas fa-save me-2"></i>Сохранить токен
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Add token
document.getElementById('addTokenForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    
    const formData = new FormData(this);
    const data = {
        action: 'create',
        account_id: formData.get('account_id'),
        name: formData.get('name'),
        token: formData.get('token'),
        tag: formData.get('tag')
    };
    
    try {
        const response = await fetch('tokens_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(data)
        });
        
        const result = await response.json();
        
        if (result.success) {
            alert('Токен успешно добавлен!');
            location.reload();
        } else {
            alert('Ошибка: ' + (result.error || 'Неизвестная ошибка'));
        }
    } catch (err) {
        alert('Ошибка сети: ' + err.message);
    }
});

// Delete token
async function deleteToken(tokenId, tokenName) {
    if (!confirm(`Удалить токен "${tokenName}"?`)) return;
    
    try {
        const response = await fetch('tokens_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: 'delete',
                token_id: tokenId
            })
        });
        
        const result = await response.json();
        
        if (result.success) {
            alert('Токен удален');
            location.reload();
        } else {
            alert('Ошибка: ' + (result.error || 'Неизвестная ошибка'));
        }
    } catch (err) {
        alert('Ошибка сети: ' + err.message);
    }
}

// Copy token to clipboard
function copyToken(token) {
    navigator.clipboard.writeText(token).then(() => {
        // Show temporary success message
        const btn = event.target.closest('button');
        const originalHTML = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-check"></i>';
        btn.classList.add('btn-success');
        btn.classList.remove('btn-outline-secondary');
        
        setTimeout(() => {
            btn.innerHTML = originalHTML;
            btn.classList.remove('btn-success');
            btn.classList.add('btn-outline-secondary');
        }, 1500);
    }).catch(err => {
        alert('Не удалось скопировать: ' + err.message);
    });
}

// Export tokens
async function exportTokens() {
    try {
        const response = await fetch('tokens_api.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'export' })
        });
        
        const result = await response.json();
        
        if (result.success) {
            // Download CSV
            const blob = new Blob([result.csv], { type: 'text/csv' });
            const url = window.URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = 'api_tokens_' + new Date().toISOString().split('T')[0] + '.csv';
            a.click();
            window.URL.revokeObjectURL(url);
        } else {
            alert('Ошибка экспорта: ' + (result.error || 'Unknown'));
        }
    } catch (err) {
        alert('Ошибка: ' + err.message);
    }
}
</script>

<?php include 'footer.php'; ?>

