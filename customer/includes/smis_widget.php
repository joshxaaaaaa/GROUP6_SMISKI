<?php
$smisSignedIn = smisCurrentUserId() !== null;
?>
<div class="smis" id="smis" data-api="smis_api.php" data-signed-in="<?= $smisSignedIn ? '1' : '0' ?>" data-max="<?= SMIS_MAX_MESSAGE_LENGTH ?>">
    <button type="button" class="smis-launcher" id="smisLauncher" aria-controls="smisPanel" aria-expanded="false" aria-label="Ask SMIS, the shopping assistant">
        <span class="smis-launcher-icon" aria-hidden="true"><i class="fa-solid fa-comment-dots"></i></span>
        <span class="smis-launcher-label">Ask SMIS</span>
    </button>

    <section class="smis-panel" id="smisPanel" role="dialog" aria-modal="false" aria-labelledby="smisTitle" hidden>
        <header class="smis-head">
            <span class="smis-avatar" aria-hidden="true"><img src="../assets/ecommerce-logo.png" alt=""></span>
            <div class="smis-head-text">
                <h2 id="smisTitle">SMIS</h2>
                <p>Smiski shopping assistant <span class="smis-ai-tag">AI</span></p>
            </div>
            <button type="button" class="smis-icon-btn" id="smisChipsToggle" title="Quick questions" aria-label="Show quick questions" aria-controls="smisChips" aria-expanded="true"><i class="fa-solid fa-bolt" aria-hidden="true"></i></button>
            <button type="button" class="smis-icon-btn" id="smisReset" title="Start a new chat" aria-label="Start a new chat"><i class="fa-solid fa-rotate-right" aria-hidden="true"></i></button>
            <button type="button" class="smis-icon-btn aqua-close-orb" id="smisClose" title="Close chat" aria-label="Close chat"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
        </header>

        <div class="smis-log" id="smisLog" role="log" aria-live="polite" aria-relevant="additions" tabindex="0" aria-label="Chat messages"></div>

        <div class="smis-chips" id="smisChips" role="group" aria-label="Quick questions">
            <?php foreach (smisStarterChips($smisSignedIn) as $chip): ?>
            <button type="button" class="smis-chip" data-ask="<?= htmlspecialchars($chip['ask'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($chip['label'], ENT_QUOTES, 'UTF-8') ?></button>
            <?php endforeach; ?>
        </div>

        <form class="smis-handoff" id="smisHandoff" hidden>
            <label for="smisHandoffNote">Send this chat to our team</label>
            <textarea id="smisHandoffNote" rows="2" maxlength="<?= SMIS_MAX_NOTE_LENGTH ?>" placeholder="Anything to add? (optional)"></textarea>
            <div class="smis-handoff-actions">
                <button type="button" class="btn btn-secondary btn-sm" id="smisHandoffCancel">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send to team</button>
            </div>
        </form>

        <form class="smis-composer" id="smisForm" autocomplete="off">
            <label for="smisInput" class="sr-only">Message SMIS</label>
            <textarea id="smisInput" rows="1" maxlength="<?= SMIS_MAX_MESSAGE_LENGTH ?>" placeholder="Ask about products, shipping, orders…"></textarea>
            <button type="submit" class="smis-send" id="smisSend" aria-label="Send message"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i></button>
        </form>
        <div class="smis-foot">
            <span id="smisCounter" class="smis-counter" aria-live="polite"></span>
            <span>SMIS is an AI and can make mistakes.</span>
            <button type="button" class="smis-link-btn" id="smisPerson"><i class="fa-solid fa-headset" aria-hidden="true"></i> Talk to a person</button>
        </div>
    </section>
</div>
