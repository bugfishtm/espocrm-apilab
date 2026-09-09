<div class="al-modal">
    <div class="al-note" data-role="intro"></div>

    <div class="al-form">
        <div class="al-form-row">
            <label>Allowed schemes</label>
            <input type="text" data-role="apiLabAllowedSchemes" placeholder="http, https">
        </div>

        <div class="al-form-row">
            <label>Host allow list</label>
            <input type="text" data-role="apiLabHostAllowList" placeholder="empty = any host">
        </div>

        <div class="al-form-row">
            <label>Host deny list</label>
            <input type="text" data-role="apiLabHostDenyList" placeholder="*.internal, 169.254.*">
        </div>

        <div class="al-form-row">
            <label>Maximum timeout (seconds)</label>
            <input type="number" data-role="apiLabMaxTimeout">
        </div>

        <div class="al-form-row">
            <label>Maximum response size (bytes)</label>
            <input type="number" data-role="apiLabMaxResponseSize">
        </div>

        <div class="al-form-row">
            <label>Maximum stored body size (bytes)</label>
            <input type="number" data-role="apiLabMaxStoredBodySize">
        </div>

        <div class="al-form-row">
            <label>Delete exchanges after (days, 0 keeps)</label>
            <input type="number" data-role="apiLabExchangeRetentionDays">
        </div>

        <div class="al-form-row">
            <label>Block private networks</label>
            <input type="checkbox" data-role="apiLabBlockPrivateNetworks">
            <div class="al-hint">Refuse hosts that resolve to loopback, link-local or RFC1918 addresses.
                Leave off if you test internal APIs.</div>
        </div>

        <div class="al-form-row">
            <label>Allow non-admins to send</label>
            <input type="checkbox" data-role="apiLabAllowNonAdminExecution">
            <div class="al-hint">They also need ACL access to API Request records.</div>
        </div>
    </div>

    <h5 class="al-subhead">This server</h5>
    <table class="al-table"><tbody data-role="system"></tbody></table>
</div>
