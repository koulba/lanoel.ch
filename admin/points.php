<?php
require_once '../config/database.php';

if (!isLoggedIn() || !isAdmin()) {
    redirect('../login.php');
}

// Colonnes pour mémoriser la place de chaque joueur dans les jeux individuels
function ensurePointsHistoryPositions($pdo) {
    if (!empty($_SESSION['points_history_schema_v1'])) return;
    $hasColumn = $pdo->query("SHOW COLUMNS FROM points_history LIKE 'player1_position'")->fetch();
    if (!$hasColumn) {
        $pdo->exec("ALTER TABLE points_history
            ADD COLUMN player1_position INT DEFAULT NULL,
            ADD COLUMN player2_position INT DEFAULT NULL");
    }
    $_SESSION['points_history_schema_v1'] = 1;
}
ensurePointsHistoryPositions($pdo);

// Barème pour 10 joueurs : le dernier gagne 1 pt, +1 par place, bonus podium (+1 / +2 / +4)
// Remplace une seule fois les anciens barèmes par défaut (6 places, puis 11 places) ; un barème modifié à la main n'est pas touché
function ensurePresetFor10($pdo) {
    if (!empty($_SESSION['preset_v3'])) return;
    $rows = $pdo->query("SELECT position, points FROM scoring_preset_details WHERE preset_id = 1 ORDER BY position")
                ->fetchAll(PDO::FETCH_KEY_PAIR);
    $oldDefaults = [
        [1 => 16, 2 => 13, 3 => 10, 4 => 7, 5 => 5, 6 => 3],
        [1 => 15, 2 => 12, 3 => 10, 4 => 8, 5 => 7, 6 => 6, 7 => 5, 8 => 4, 9 => 3, 10 => 2, 11 => 1],
    ];
    if (in_array(array_map('intval', $rows), $oldDefaults)) {
        $newPreset = [1 => 14, 2 => 11, 3 => 9, 4 => 7, 5 => 6, 6 => 5, 7 => 4, 8 => 3, 9 => 2, 10 => 1];
        $pdo->beginTransaction();
        $pdo->exec("DELETE FROM scoring_preset_details WHERE preset_id = 1");
        $insert = $pdo->prepare("INSERT INTO scoring_preset_details (preset_id, position, points) VALUES (1, ?, ?)");
        foreach ($newPreset as $position => $points) {
            $insert->execute([$position, $points]);
        }
        $pdo->commit();
    }
    $_SESSION['preset_v3'] = 1;
}
ensurePresetFor10($pdo);

// Barème : position => points (au-delà du barème : 0 point)
$preset = [];
foreach ($pdo->query("SELECT position, points FROM scoring_preset_details WHERE preset_id = 1 ORDER BY position") as $row) {
    $preset[(int)$row['position']] = (int)$row['points'];
}
function pointsForPosition($preset, $position) {
    return $preset[$position] ?? 0;
}

// Les lignes « classement » d'un jeu (par opposition aux bonus/malus saisis à la main)
const RANKED_ROWS = "(position IS NOT NULL OR player1_position IS NOT NULL OR player2_position IS NOT NULL)";

// Jeux joués en 2 grandes équipes : chaque joueur garde son score perso et reçoit les points de son camp.
// Les joueurs qui ne sont pas listés dans 'team1' vont dans l'équipe 2 (modifiable à la saisie).
const CAMP_GAMES = [
    'pratfall' => ['win' => 6, 'lose' => 0, 'team1' => ['Way', 'Liem', 'Julien', 'Thierry', 'Kioz0m']],
];
function normalizeName($name) {
    return mb_strtolower(trim((string)$name), 'UTF-8');
}
function campConfig($gameName) {
    return CAMP_GAMES[normalizeName($gameName)] ?? null;
}

// Équipes avec leurs joueurs
$teams = $pdo->query("
    SELECT t.id, t.name, t.points, t.player1_id, t.player2_id,
           u1.username AS player1_name, u2.username AS player2_name
    FROM teams t
    LEFT JOIN users u1 ON t.player1_id = u1.id
    LEFT JOIN users u2 ON t.player2_id = u2.id
    ORDER BY t.name
")->fetchAll();

$success = '';
$error = '';

// ---------------------------------------------------------------------------
// Changer le mode de score d'un jeu (équipe / individuel)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_mode'])) {
    $gameId = (int)$_POST['game_id'];
    $mode = $_POST['scoring_mode'] === 'individual' ? 'individual' : 'team';
    $pdo->prepare("UPDATE games SET scoring_mode = ? WHERE id = ?")->execute([$mode, $gameId]);
    redirect('points.php?game=' . $gameId);
}

// ---------------------------------------------------------------------------
// Enregistrer le classement complet d'un jeu (remplace la saisie précédente)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_game_scores'])) {
    $gameId = (int)$_POST['game_id'];
    $stmt = $pdo->prepare("SELECT id, name, scoring_mode FROM games WHERE id = ?");
    $stmt->execute([$gameId]);
    $game = $stmt->fetch();
    $positions = $_POST['pos'] ?? [];
    $campGame = $game ? campConfig($game['name']) : null;
    $winner = (int)($_POST['winner'] ?? 0);

    if ($campGame && !in_array($winner, [1, 2], true)) {
        $_SESSION['error_message'] = "Choisis l'équipe gagnante.";
    } elseif ($game) {
        $pdo->beginTransaction();
        try {
            // 1. Annuler l'ancien classement de ce jeu
            $stmt = $pdo->prepare("SELECT id, team_id, points FROM points_history WHERE game_id = ? AND " . RANKED_ROWS);
            $stmt->execute([$gameId]);
            $undo = $pdo->prepare("UPDATE teams SET points = points - ? WHERE id = ?");
            $del = $pdo->prepare("DELETE FROM points_history WHERE id = ?");
            foreach ($stmt->fetchAll() as $old) {
                $undo->execute([$old['points'], $old['team_id']]);
                $del->execute([$old['id']]);
            }

            // 2. Enregistrer le nouveau
            $add = $pdo->prepare("UPDATE teams SET points = points + ? WHERE id = ?");
            $insertTeam = $pdo->prepare("
                INSERT INTO points_history (team_id, game_id, points, position, reason)
                VALUES (?, ?, ?, ?, ?)
            ");
            $insertIndividual = $pdo->prepare("
                INSERT INTO points_history (team_id, game_id, points, player1_points, player2_points, player1_position, player2_position, reason)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $saved = 0;

            foreach ($teams as $team) {
                $tid = $team['id'];
                if ($campGame) {
                    $camp = (int)($_POST['camp'][$tid] ?? 0);
                    if (!in_array($camp, [1, 2], true)) continue;
                    $won = $camp === $winner;
                    $pts = $won ? $campGame['win'] : $campGame['lose'];
                    // La raison sert aussi à retrouver l'équipe du joueur quand on rouvre le jeu
                    $insertTeam->execute([$tid, $gameId, $pts, $won ? 1 : 2, "Équipe $camp · " . ($won ? 'gagné' : 'perdu')]);
                    $add->execute([$pts, $tid]);
                } elseif ($game['scoring_mode'] === 'individual') {
                    $p1 = (int)($positions[$tid][1] ?? 0) ?: null;
                    $p2 = (int)($positions[$tid][2] ?? 0) ?: null;
                    if (!$p1 && !$p2) continue;
                    $pts1 = $p1 ? pointsForPosition($preset, $p1) : 0;
                    $pts2 = $p2 ? pointsForPosition($preset, $p2) : 0;
                    $insertIndividual->execute([$tid, $gameId, $pts1 + $pts2, $pts1, $pts2, $p1, $p2, 'Classement individuel']);
                    $add->execute([$pts1 + $pts2, $tid]);
                } else {
                    $p = (int)($positions[$tid] ?? 0);
                    if ($p <= 0) continue;
                    $pts = pointsForPosition($preset, $p);
                    $insertTeam->execute([$tid, $gameId, $pts, $p, "Position $p"]);
                    $add->execute([$pts, $tid]);
                }
                $saved++;
            }

            $pdo->commit();
            $_SESSION['success_message'] = "Classement enregistré ($saved " . ($campGame ? 'joueur(s)' : 'équipe(s)') . ").";
        } catch (Throwable $e) {
            $pdo->rollBack();
            $_SESSION['error_message'] = "Erreur, rien n'a été enregistré : " . $e->getMessage();
        }
    }
    redirect('points.php?game=' . $gameId);
}

// ---------------------------------------------------------------------------
// Bonus / malus manuel
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_bonus'])) {
    $teamId = (int)($_POST['team_id'] ?? 0);
    $gameId = (int)($_POST['game_id'] ?? 0) ?: null;
    $points = (int)($_POST['points'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');

    if ($teamId && $points !== 0) {
        $pdo->prepare("UPDATE teams SET points = points + ? WHERE id = ?")->execute([$points, $teamId]);
        $pdo->prepare("INSERT INTO points_history (team_id, game_id, points, reason) VALUES (?, ?, ?, ?)")
            ->execute([$teamId, $gameId, $points, $reason]);
        $_SESSION['success_message'] = "Bonus/malus enregistré (" . ($points > 0 ? '+' : '') . "$points pts).";
    } else {
        $_SESSION['error_message'] = "Choisissez une équipe et un nombre de points différent de 0.";
    }
    redirect('points.php' . (isset($_GET['game']) ? '?game=' . (int)$_GET['game'] : ''));
}

// ---------------------------------------------------------------------------
// Supprimer une entrée de l'historique et ajuster les points
// ---------------------------------------------------------------------------
if (isset($_GET['delete'])) {
    $stmt = $pdo->prepare("SELECT team_id, points FROM points_history WHERE id = ?");
    $stmt->execute([(int)$_GET['delete']]);
    $entry = $stmt->fetch();
    if ($entry) {
        $pdo->prepare("UPDATE teams SET points = points - ? WHERE id = ?")->execute([$entry['points'], $entry['team_id']]);
        $pdo->prepare("DELETE FROM points_history WHERE id = ?")->execute([(int)$_GET['delete']]);
        $_SESSION['success_message'] = "Entrée supprimée et points ajustés.";
    }
    redirect('points.php');
}

if (isset($_SESSION['success_message'])) { $success = $_SESSION['success_message']; unset($_SESSION['success_message']); }
if (isset($_SESSION['error_message']))   { $error = $_SESSION['error_message'];     unset($_SESSION['error_message']); }

// ---------------------------------------------------------------------------
// Données d'affichage
// ---------------------------------------------------------------------------
$games = $pdo->query("SELECT id, name, scoring_mode FROM games ORDER BY name")->fetchAll();
$gamesById = array_column($games, null, 'id');

// Jeux déjà classés
$scoredGameIds = $pdo->query("
    SELECT game_id FROM points_history
    WHERE game_id IS NOT NULL AND " . RANKED_ROWS . "
    GROUP BY game_id ORDER BY MIN(created_at)
")->fetchAll(PDO::FETCH_COLUMN);

// Jeu sélectionné et sa saisie actuelle (pour pré-remplir la grille)
$selectedGame = isset($_GET['game']) ? ($gamesById[(int)$_GET['game']] ?? null) : null;
$current = [];
if ($selectedGame) {
    $stmt = $pdo->prepare("SELECT team_id, position, player1_position, player2_position, reason FROM points_history WHERE game_id = ? AND " . RANKED_ROWS);
    $stmt->execute([$selectedGame['id']]);
    foreach ($stmt as $row) {
        $current[$row['team_id']] = $row;
    }
}

// Jeu en 2 équipes : composition (celle enregistrée, sinon celle par défaut) et gagnant
$campGame = $selectedGame ? campConfig($selectedGame['name']) : null;
$camps = [];
$campWinner = 0;
$campMissing = [];
if ($campGame) {
    $wanted = array_map('normalizeName', $campGame['team1']);
    $found = [];
    foreach ($teams as $t) {
        $names = [normalizeName($t['player1_name']), normalizeName($t['name'])];
        $match = array_intersect($wanted, $names);
        $found = array_merge($found, $match);
        $camps[$t['id']] = $match ? 1 : 2;
    }
    if ($current) {
        foreach ($teams as $t) {
            $row = $current[$t['id']] ?? null;
            $camps[$t['id']] = $row && preg_match('/^Équipe ([12]) /u', (string)$row['reason'], $m) ? (int)$m[1] : 0;
            if ($camps[$t['id']] && (int)$row['position'] === 1) $campWinner = $camps[$t['id']];
        }
    } else {
        $campMissing = array_filter($campGame['team1'], function ($n) use ($found) {
            return !in_array(normalizeName($n), $found, true);
        });
    }
}

// Nombre de places proposées : au moins le barème, au moins le nombre de concurrents
$competitors = 0;
foreach ($teams as $t) {
    $competitors += ($selectedGame && $selectedGame['scoring_mode'] === 'individual')
        ? (int)!empty($t['player1_id']) + (int)!empty($t['player2_id'])
        : 1;
}
$maxPosition = max(count($preset), $competitors, 1);

// Tableau des scores : points par équipe et par jeu
$matrix = [];
$matrixGames = [];
foreach ($pdo->query("SELECT team_id, game_id, SUM(points) AS pts, MIN(created_at) AS first FROM points_history GROUP BY team_id, game_id ORDER BY first") as $row) {
    $gid = $row['game_id'] === null ? 'bonus' : (int)$row['game_id'];
    $matrix[$row['team_id']][$gid] = ($matrix[$row['team_id']][$gid] ?? 0) + (int)$row['pts'];
    if ($gid !== 'bonus' && !in_array($gid, $matrixGames, true)) $matrixGames[] = $gid;
}
$hasBonus = false;
foreach ($matrix as $cols) { if (isset($cols['bonus'])) { $hasBonus = true; break; } }
$ranking = $teams;
usort($ranking, function ($a, $b) { return $b['points'] - $a['points']; });

// Historique
$history = $pdo->query("
    SELECT ph.*, t.name AS team_name, g.name AS game_name,
           u1.username AS player1_name, u2.username AS player2_name
    FROM points_history ph
    LEFT JOIN teams t ON ph.team_id = t.id
    LEFT JOIN games g ON ph.game_id = g.id
    LEFT JOIN users u1 ON t.player1_id = u1.id
    LEFT JOIN users u2 ON t.player2_id = u2.id
    ORDER BY ph.created_at DESC
    LIMIT 50
")->fetchAll();

function placeLabel($p) {
    $medals = [1 => '🥇', 2 => '🥈', 3 => '🥉'];
    return $medals[$p] ?? $p . 'e';
}

$pageTitle = "Gestion des points";
$isAdmin = true;
include '../includes/header.php';
?>

<div class="container">
    <div class="admin-header">
        <h1>⚡ Gestion des Points</h1>
        <a href="index.php" class="btn-secondary">← Retour</a>
    </div>

    <?php if ($success): ?><div class="alert alert-success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <!-- 1. Choix du jeu -->
    <div class="card">
        <h2>1. Choisis le jeu</h2>
        <div class="game-chips">
            <?php foreach ($games as $g):
                $isScored = in_array((int)$g['id'], array_map('intval', $scoredGameIds), true);
                $isActive = $selectedGame && (int)$selectedGame['id'] === (int)$g['id'];
            ?>
                <a href="?game=<?= $g['id'] ?>" class="game-chip <?= $isScored ? 'scored' : '' ?> <?= $isActive ? 'active' : '' ?>">
                    <?= $isScored ? '✓ ' : '' ?><?= htmlspecialchars($g['name']) ?>
                    <small><?= campConfig($g['name']) ? '2 équipes' : ($g['scoring_mode'] === 'individual' ? 'indiv.' : 'équipe') ?></small>
                </a>
            <?php endforeach; ?>
        </div>
        <p class="hint">✓ = classement déjà saisi (tu peux le rouvrir pour le corriger).</p>
    </div>

    <!-- 2. Classement du jeu -->
    <?php if ($campGame): ?>
    <div class="card">
        <h2>2. Résultat — <?= htmlspecialchars($selectedGame['name']) ?></h2>
        <p class="hint">
            Vérifie les équipes, puis clique l'équipe gagnante. Mets « — » pour ceux qui n'ont pas joué.
            <br>Gagnants : <?= $campGame['win'] ?> pts par joueur · Perdants : <?= $campGame['lose'] ?> pt.
            <?php if (!empty($current)): ?><br><strong>Ce jeu est déjà saisi :</strong> enregistrer remplace l'ancien résultat (les bonus/malus ne sont pas touchés).<?php endif; ?>
        </p>
        <?php if ($campMissing): ?>
            <div class="alert alert-error">Pseudo introuvable : <?= htmlspecialchars(implode(', ', $campMissing)) ?>. Place ces joueurs à la main dans l'équipe 1.</div>
        <?php endif; ?>

        <form method="POST" id="campForm">
            <input type="hidden" name="game_id" value="<?= $selectedGame['id'] ?>">
            <input type="hidden" name="save_game_scores" value="1">

            <div class="score-grid">
                <?php foreach ($teams as $team): $tid = $team['id']; ?>
                    <div class="score-team">
                        <div class="score-row">
                            <div class="score-name"><?= htmlspecialchars($team['name']) ?></div>
                            <div class="place-picker">
                                <?php foreach ([0 => '—', 1 => 'Équipe 1', 2 => 'Équipe 2'] as $c => $label): ?>
                                    <label class="place <?= $c === 0 ? 'none' : '' ?>">
                                        <input type="radio" name="camp[<?= $tid ?>]" value="<?= $c ?>" <?= $camps[$tid] === $c ? 'checked' : '' ?>>
                                        <span><?= $label ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <h3 style="margin: 22px 0 10px;">Équipe gagnante</h3>
            <div class="place-picker">
                <?php foreach ([1, 2] as $c): ?>
                    <label class="place">
                        <input type="radio" name="winner" value="<?= $c ?>" required <?= $campWinner === $c ? 'checked' : '' ?>>
                        <span>🏆 Équipe <?= $c ?><small data-camp-count="<?= $c ?>"></small></span>
                    </label>
                <?php endforeach; ?>
            </div>

            <div class="score-actions">
                <button type="submit" class="btn-primary">💾 Enregistrer le résultat</button>
            </div>
        </form>
    </div>
    <script>
    (function () {
        const form = document.getElementById('campForm');
        function count() {
            form.querySelectorAll('[data-camp-count]').forEach(el => {
                const n = form.querySelectorAll('input[name^="camp["][value="' + el.dataset.campCount + '"]:checked').length;
                el.textContent = n + ' joueur' + (n > 1 ? 's' : '');
            });
        }
        form.addEventListener('change', count);
        count();
    })();
    </script>
    <?php elseif ($selectedGame):
        $isIndividual = $selectedGame['scoring_mode'] === 'individual';
    ?>
    <div class="card">
        <div class="scores-head">
            <h2>2. Classement — <?= htmlspecialchars($selectedGame['name']) ?></h2>
            <form method="POST" class="mode-switch">
                <input type="hidden" name="game_id" value="<?= $selectedGame['id'] ?>">
                <input type="hidden" name="set_mode" value="1">
                <button name="scoring_mode" value="team" class="<?= !$isIndividual ? 'on' : '' ?>">👥 Par équipe</button>
                <button name="scoring_mode" value="individual" class="<?= $isIndividual ? 'on' : '' ?>">👤 Individuel</button>
            </form>
        </div>

        <p class="hint">
            Clique la place de chaque <?= $isIndividual ? 'joueur' : 'équipe' ?>. Laisse « — » pour ceux qui n'ont pas joué.
            Les ex æquo sont autorisés (signalés en orange) et gagnent les mêmes points.
            <br>Barème : <?= implode(' · ', array_map(function ($p, $pts) { return placeLabel($p) . ' ' . $pts; }, array_keys($preset), $preset)) ?> pts.
            <?php if (!empty($current)): ?><br><strong>Ce jeu est déjà classé :</strong> enregistrer remplace l'ancien classement (les bonus/malus ne sont pas touchés).<?php endif; ?>
        </p>

        <form method="POST" id="scoresForm">
            <input type="hidden" name="game_id" value="<?= $selectedGame['id'] ?>">
            <input type="hidden" name="save_game_scores" value="1">

            <div class="score-grid" style="--places: <?= $maxPosition ?>">
                <?php foreach ($teams as $team):
                    $tid = $team['id'];
                    $rows = $isIndividual
                        ? array_filter([
                            1 => $team['player1_id'] ? $team['player1_name'] : null,
                            2 => $team['player2_id'] ? $team['player2_name'] : null,
                          ])
                        : [0 => null];
                    if (empty($rows)) continue;
                ?>
                    <div class="score-team" data-team="<?= $tid ?>">
                        <?php foreach ($rows as $slot => $playerName):
                            $field = $isIndividual ? "pos[$tid][$slot]" : "pos[$tid]";
                            $currentPos = $isIndividual
                                ? (int)($current[$tid]["player{$slot}_position"] ?? 0)
                                : (int)($current[$tid]['position'] ?? 0);
                        ?>
                            <div class="score-row">
                                <div class="score-name">
                                    <?php if ($isIndividual): ?>
                                        <?= htmlspecialchars($playerName) ?>
                                        <?php if ($team['player2_id']): ?><small><?= htmlspecialchars($team['name']) ?></small><?php endif; ?>
                                    <?php else: ?>
                                        <?= htmlspecialchars($team['name']) ?>
                                        <?php if ($team['player1_name'] && $team['player2_name']): ?>
                                            <small><?= htmlspecialchars($team['player1_name']) ?> & <?= htmlspecialchars($team['player2_name']) ?></small>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                                <div class="place-picker">
                                    <label class="place none">
                                        <input type="radio" name="<?= $field ?>" value="" <?= $currentPos === 0 ? 'checked' : '' ?>>
                                        <span>—</span>
                                    </label>
                                    <?php for ($p = 1; $p <= $maxPosition; $p++): ?>
                                        <label class="place">
                                            <input type="radio" name="<?= $field ?>" value="<?= $p ?>" data-points="<?= pointsForPosition($preset, $p) ?>" <?= $currentPos === $p ? 'checked' : '' ?>>
                                            <span><?= placeLabel($p) ?><small><?= pointsForPosition($preset, $p) ?> pts</small></span>
                                        </label>
                                    <?php endfor; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        <div class="score-total">+<span>0</span> pts</div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="score-actions">
                <button type="button" class="btn-secondary" id="clearScores">Tout remettre à « — »</button>
                <button type="submit" class="btn-primary">💾 Enregistrer le classement</button>
            </div>
        </form>
    </div>
    <?php endif; ?>

    <!-- Tableau des scores -->
    <div class="card">
        <h2>📊 Tableau des scores</h2>
        <?php if (empty($teams)): ?>
            <p class="empty-state">Aucune équipe créée</p>
        <?php else: ?>
            <div class="matrix-wrap">
                <table class="table score-matrix">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Équipe</th>
                            <?php foreach ($matrixGames as $gid): ?>
                                <th><a href="?game=<?= $gid ?>"><?= htmlspecialchars($gamesById[$gid]['name'] ?? 'Jeu supprimé') ?></a></th>
                            <?php endforeach; ?>
                            <?php if ($hasBonus): ?><th>Bonus</th><?php endif; ?>
                            <th>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ranking as $i => $team): ?>
                            <tr>
                                <td><?= placeLabel($i + 1) ?></td>
                                <td><?= htmlspecialchars($team['name']) ?></td>
                                <?php foreach ($matrixGames as $gid): $v = $matrix[$team['id']][$gid] ?? null; ?>
                                    <td class="<?= $v === null ? 'empty' : '' ?>"><?= $v === null ? '·' : $v ?></td>
                                <?php endforeach; ?>
                                <?php if ($hasBonus): $v = $matrix[$team['id']]['bonus'] ?? null; ?>
                                    <td class="<?= $v === null ? 'empty' : '' ?>"><?= $v === null ? '·' : ($v > 0 ? '+' : '') . $v ?></td>
                                <?php endif; ?>
                                <td><strong><?= $team['points'] ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- Bonus / malus -->
    <details class="card">
        <summary><h2 style="display:inline">✏️ Bonus / malus manuel</h2></summary>
        <form method="POST" class="form" style="margin-top: 18px;">
            <div class="form-group">
                <label>Équipe *</label>
                <select name="team_id" required>
                    <option value="">Sélectionner une équipe</option>
                    <?php foreach ($teams as $team): ?>
                        <option value="<?= $team['id'] ?>"><?= htmlspecialchars($team['name']) ?> (<?= $team['points'] ?> pts)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Jeu (optionnel)</label>
                <select name="game_id">
                    <option value="">Aucun jeu spécifique</option>
                    <?php foreach ($games as $g): ?>
                        <option value="<?= $g['id'] ?>" <?= $selectedGame && $selectedGame['id'] == $g['id'] ? 'selected' : '' ?>><?= htmlspecialchars($g['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label>Points * (négatif pour retirer)</label>
                <input type="number" name="points" placeholder="Ex: 5 ou -3" required>
            </div>
            <div class="form-group">
                <label>Raison (optionnel)</label>
                <input type="text" name="reason" placeholder="Ex: Bonus fair-play">
            </div>
            <button type="submit" name="add_bonus" class="btn-primary">Ajouter</button>
        </form>
    </details>

    <!-- Historique -->
    <div class="card">
        <h2>📜 Historique des points (50 dernières entrées)</h2>
        <?php if (count($history) > 0): ?>
            <table class="table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Équipe</th>
                        <th>Jeu</th>
                        <th>Points</th>
                        <th>Détails</th>
                        <th>Raison</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($history as $entry): ?>
                        <tr>
                            <td><?= date('d/m/Y H:i', strtotime($entry['created_at'])) ?></td>
                            <td><?= htmlspecialchars($entry['team_name'] ?? '') ?></td>
                            <td><?= $entry['game_name'] ? htmlspecialchars($entry['game_name']) : '-' ?></td>
                            <td>
                                <span class="<?= $entry['points'] > 0 ? 'text-success' : 'text-danger' ?>">
                                    <strong><?= $entry['points'] > 0 ? '+' : '' ?><?= $entry['points'] ?></strong>
                                </span>
                            </td>
                            <td>
                                <?php if ($entry['player1_position'] || $entry['player2_position'] || $entry['player1_points'] || $entry['player2_points']): ?>
                                    <small style="color: var(--muted);">
                                        <?php if ($entry['player1_name']): ?>
                                            <?= htmlspecialchars($entry['player1_name']) ?>: <?= $entry['player1_position'] ? placeLabel((int)$entry['player1_position']) . ' · ' : '' ?><?= (int)$entry['player1_points'] ?> pts<br>
                                        <?php endif; ?>
                                        <?php if ($entry['player2_name']): ?>
                                            <?= htmlspecialchars($entry['player2_name']) ?>: <?= $entry['player2_position'] ? placeLabel((int)$entry['player2_position']) . ' · ' : '' ?><?= (int)$entry['player2_points'] ?> pts
                                        <?php endif; ?>
                                    </small>
                                <?php elseif ($entry['position']): ?>
                                    <small style="color: var(--muted);"><?= placeLabel((int)$entry['position']) ?></small>
                                <?php else: ?>
                                    -
                                <?php endif; ?>
                            </td>
                            <td><?= $entry['reason'] ? htmlspecialchars($entry['reason']) : '-' ?></td>
                            <td>
                                <a href="?delete=<?= $entry['id'] ?>" class="btn-delete"
                                   onclick="return confirm('Supprimer cette entrée et ajuster les points ?')">🗑️</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="empty-state">Aucun historique</p>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    const form = document.getElementById('scoresForm');
    if (!form) return;

    function refresh() {
        // Total par équipe
        form.querySelectorAll('.score-team').forEach(team => {
            let total = 0;
            team.querySelectorAll('input[type=radio]:checked').forEach(r => total += parseInt(r.dataset.points || 0, 10));
            team.querySelector('.score-total span').textContent = total;
            team.classList.toggle('has-score', team.querySelector('input[type=radio]:checked:not([value=""])') !== null);
        });

        // Ex æquo : places choisies plusieurs fois
        const counts = {};
        form.querySelectorAll('input[type=radio]:checked:not([value=""])').forEach(r => counts[r.value] = (counts[r.value] || 0) + 1);
        form.querySelectorAll('.place input[type=radio]').forEach(r => {
            r.parentElement.classList.toggle('tie', r.checked && r.value !== '' && counts[r.value] > 1);
        });
    }

    form.addEventListener('change', refresh);
    document.getElementById('clearScores').addEventListener('click', () => {
        form.querySelectorAll('.place.none input').forEach(r => r.checked = true);
        refresh();
    });
    refresh();
})();
</script>

<?php include '../includes/footer.php'; ?>
