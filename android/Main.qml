pragma ComponentBehavior: Bound

import QtQuick
import QtQuick.Controls
import QtCore
import QtPositioning
import SvxlinkReflector.Client 1.0
import "ProfileUtils.js" as ProfileUtils

Window {
    id: window

    width: 360
    height: 640
    visible: true
    title: qsTr("Latry FRN STAGING")

    Binding {
        target: PagerClient
        property: "profileCallsign"
        value: window.selectedProfile
            ? window.selectedProfile.callsign : ""
    }

    readonly property bool pagerNodeConnected:
        ReflectorClient.isConnected
        && !!window.selectedProfile
        && ReflectorClient.connectedCallsign.trim().toUpperCase()
            === window.selectedProfile.callsign.trim().toUpperCase()

    onPagerNodeConnectedChanged: {
        if (window.pagerNodeConnected) {
            Qt.callLater(function() {
                if (window.pagerNodeConnected)
                    PagerClient.syncNow()
            })
        }
    }

    Binding {
        target: PagerClient
        property: "activeTalkgroup"
        value: window.pagerNodeConnected
            ? ReflectorClient.selectedTalkgroup : 0
    }
    color: "#f4f7fb"

    property bool geoTrackingEnabled: false

    readonly property bool geoAdminAllowed:
        window.geoTrackingAllowed
        && ReflectorClient.portalGeoShareEnabled
        && ReflectorClient.portalGeoLocationMode !== "off"
    property bool geoTrackSyncBusy: false

    // SMART tracking state
    property double geoLastTrackPointMs: 0
    property double geoLastPortalUpdateMs: 0
    property bool geoLastPositionStationary: true
    property double geoStationarySinceMs: 0
    property var geoLastTrackCoordinate: null

    // AI movement status shown on the GEO map.
    property string geoMovementIcon: "📍"
    property bool geoMovementWasMoving: false
    property var geoMovementTransitions: []

    readonly property bool geoTrackingAllowed:
        ReflectorClient.portalCapabilities
        && ReflectorClient.portalCapabilities.indexOf(
               "APP_GEO_TRACKING") >= 0

    onGeoAdminAllowedChanged: {
        if (!window.geoAdminAllowed) {
            window.geoTrackingEnabled = false
            TrackStore.stopSession()
            return
        }

        window.geoTrackingEnabled =
            saved.geoTrackingUserEnabled
    }

    function updateGeoMovementIcon(speedKmh, stationary) {
        const nowMs = Date.now()
        const moving = !stationary

        let transitions =
            window.geoMovementTransitions || []

        // Obdržimo samo spremembe zadnjih 5 minut.
        transitions = transitions.filter(function(t) {
            return nowMs - Number(t) <= 5 * 60 * 1000
        })

        if (moving !== window.geoMovementWasMoving) {
            transitions.push(nowMs)
            window.geoMovementWasMoving = moving
        }

        window.geoMovementTransitions = transitions

        // GO -> STOP -> GO oziroma več hitrih sprememb.
        if (transitions.length >= 3) {
            window.geoMovementIcon = "🐎"
            return
        }

        if (stationary) {
            window.geoMovementIcon = "📍"
            return
        }

        if (speedKmh < 10) {
            window.geoMovementIcon = "🚶"
            return
        }

        window.geoMovementIcon = "🚗"
    }

    function geoDistanceMeters(lat1, lon1, lat2, lon2) {
        const earthRadius = 6371000
        const toRad = Math.PI / 180

        const dLat = (lat2 - lat1) * toRad
        const dLon = (lon2 - lon1) * toRad

        const a =
            Math.sin(dLat / 2) * Math.sin(dLat / 2)
            + Math.cos(lat1 * toRad)
            * Math.cos(lat2 * toRad)
            * Math.sin(dLon / 2)
            * Math.sin(dLon / 2)

        return earthRadius
            * 2
            * Math.atan2(
                Math.sqrt(a),
                Math.sqrt(1 - a))
    }

    function geoSmartStationaryIntervalMs(stationaryMs) {
        // Kratek postanek.
        if (stationaryMs < 5 * 60 * 1000)
            return 2 * 60 * 1000

        // Daljši postanek.
        if (stationaryMs < 30 * 60 * 1000)
            return 5 * 60 * 1000

        // Ura ali dve na istem mestu.
        if (stationaryMs < 2 * 60 * 60 * 1000)
            return 15 * 60 * 1000

        // Dolgo mirovanje / ponoči / telefon na omarici.
        return 60 * 60 * 1000
    }

    function geoTrackRecordIntervalMs(speedKmh, stationaryMs) {
        const mode =
            String(saved.geoTrackingMode || "3600")

        if (mode === "10")
            return 10000

        if (mode === "15")
            return 15000

        if (mode === "30")
            return 30000

        if (mode === "900")
            return 15 * 60 * 1000

        if (mode === "1800")
            return 30 * 60 * 1000

        if (mode === "3600")
            return 60 * 60 * 1000

        if (mode === "60")
            return 60000

        // SMART
        if (speedKmh < 1)
            return window.geoSmartStationaryIntervalMs(
                stationaryMs)

        if (speedKmh < 10)
            return 30000

        if (speedKmh < 60)
            return 15000

        return 10000
    }

    function geoTrackingIntervalMs() {
        const mode = String(saved.geoTrackingMode || "3600")

        if (mode === "10")
            return 10000
        if (mode === "15")
            return 15000
        if (mode === "30")
            return 30000
        if (mode === "900")
            return 15 * 60 * 1000

        if (mode === "1800")
            return 30 * 60 * 1000

        if (mode === "3600")
            return 60 * 60 * 1000

        if (mode === "60")
            return 60000

        // SMART: hitrost iz QtPositioning je v m/s.
        const speed = Number(geoPositionSource.position.speed)

        if (!Number.isFinite(speed) || speed < 0)
            return 30000

        const speedKmh = speed * 3.6

        if (speedKmh < 1)
            return 60000
        if (speedKmh < 10)
            return 30000
        if (speedKmh < 60)
            return 15000

        return 10000
    }

    Timer {
        id: geoTrackSyncTimer
        interval: 5000
        repeat: true
        running: true

        onTriggered: {
            if (window.geoTrackSyncBusy
                    || TrackStore.pendingPointCount <= 0)
                return

            const points = TrackStore.pendingPoints(1)

            if (!points || points.length === 0)
                return

            window.geoTrackSyncBusy = true
            ReflectorClient.uploadPortalTrackPoint(points[0])
        }
    }

    Connections {
        target: ReflectorClient

        function onPortalTrackPointUploadFinished(
                pointId, success, error) {

            if (success)
                TrackStore.markPointSynced(pointId)

            window.geoTrackSyncBusy = false
        }
    }

    PositionSource {
        id: geoPositionSource
        active: window.geoAdminAllowed
                && window.geoTrackingEnabled
        updateInterval:
            window.geoTrackingEnabled
            && window.geoTrackingAllowed
            ? window.geoTrackingIntervalMs()
            : 60000

        onPositionChanged: {
            if (!position.coordinate.isValid)
                return

            const lat = position.coordinate.latitude
            const lon = position.coordinate.longitude

            const accuracyValue =
                Number(position.horizontalAccuracy)

            const speedValue =
                Number(position.speed)

            const headingValue =
                Number(position.direction)

            const accuracyMeters =
                Number.isFinite(accuracyValue)
                && accuracyValue >= 0
                ? accuracyValue
                : 0

            const speedKmh =
                Number.isFinite(speedValue)
                && speedValue >= 0
                ? speedValue * 3.6
                : 0

            const headingDeg =
                Number.isFinite(headingValue)
                && headingValue >= 0
                ? headingValue
                : 0

            // LOCAL-FIRST:
            // tracking point is committed to SQLite before
            // any Internet/SVXportal update is attempted.
            if (window.geoTrackingEnabled
                    && window.geoTrackingAllowed) {

                if (!TrackStore.sessionActive) {
                    const sessionId =
                        TrackStore.startSession(
                            saved.geoTrackingMode)

                    if (!sessionId)
                        window.geoTrackingEnabled = false
                }

                if (TrackStore.sessionActive) {
                    const nowMs = Date.now()

                    let distanceMeters = 0

                    if (window.geoLastTrackCoordinate) {
                        distanceMeters =
                            window.geoDistanceMeters(
                                window.geoLastTrackCoordinate.lat,
                                window.geoLastTrackCoordinate.lon,
                                lat,
                                lon)
                    }

                    // GPS na mestu lahko "plava".
                    // Prag povečamo glede na trenutno GPS accuracy.
                    const movementThreshold =
                        Math.max(
                            30,
                            accuracyMeters > 0
                                ? accuracyMeters * 2
                                : 30)

                    const realMovement =
                        speedKmh >= 1
                        || (window.geoLastTrackCoordinate
                            && distanceMeters
                               >= movementThreshold)

                    const stationary = !realMovement

                    if (stationary) {
                        if (window.geoStationarySinceMs <= 0)
                            window.geoStationarySinceMs = nowMs
                    } else {
                        window.geoStationarySinceMs = 0
                    }

                    const stationaryMs =
                        stationary
                        ? nowMs
                          - window.geoStationarySinceMs
                        : 0

                    const movementStarted =
                        window.geoLastPositionStationary
                        && !stationary

                    const recordInterval =
                        window.geoTrackRecordIntervalMs(
                            speedKmh,
                            stationaryMs)

                    const isSmartMode =
                        String(saved.geoTrackingMode || "3600") === "smart"

                    const shouldRecord =
                        window.geoLastTrackPointMs <= 0
                        || (isSmartMode && movementStarted)
                        || nowMs
                           - window.geoLastTrackPointMs
                           >= recordInterval

                    if (shouldRecord) {
                        const stored =
                            TrackStore.addPoint(
                                lat,
                                lon,
                                accuracyMeters,
                                speedKmh,
                                headingDeg,
                                saved.geoTrackingMode)

                        if (stored) {
                            window.geoLastTrackPointMs = nowMs

                            window.geoLastTrackCoordinate = {
                                lat: lat,
                                lon: lon
                            }
                        }
                    }

                    window.updateGeoMovementIcon(
                        speedKmh,
                        stationary)

                    window.geoLastPositionStationary =
                        stationary
                }
            }

            // Limit portal updates even if the position provider emits
            // more frequently than the requested GPS update interval.
            // The hourly default must not send a location on every fix.
            if (window.geoTrackingEnabled
                    && window.geoAdminAllowed) {
                const nowMs = Date.now()
                const portalInterval = window.geoTrackingIntervalMs()

                if (window.geoLastPortalUpdateMs <= 0
                        || nowMs - window.geoLastPortalUpdateMs
                           >= portalInterval) {
                    window.geoLastPortalUpdateMs = nowMs
                    ReflectorClient.updatePortalGeoLocation(
                        lat,
                        lon,
                        accuracyMeters)
                }
            }
        }
    }

    property color accentColor: "#2c5cff"
    property color surfaceColor: "#ffffff"
    property color tintedSurfaceColor: "#edf2ff"
    property color borderColor: "#d7deee"
    readonly property int contentPadding: uiMetrics.pagePadding
    property real minRxAudioLevelDb: 0.0
    property real maxRxAudioLevelDb: 9.0
    property real minTxAudioLevelDb: -12.0
    property real maxTxAudioLevelDb: 12.0
    readonly property var nodeInfoReservedKeys: ["sw", "swVer", "tip", "Website", "callsign"]

    UiMetrics {
        id: uiMetrics
        windowWidth: window.width
        windowHeight: window.height
    }

    property string selectedProfileId: ""
    property var selectedProfile: null
    property int pendingDeleteIndex: -1
    property string pendingDeleteName: ""
    property string pendingProfileSwitchId: ""
    property string pendingProfileSwitchName: ""
    property bool pendingProfileReconnectStarted: false

    onClosing: close => {
        if (stackView.depth > 1) {
            close.accepted = false
            stackView.pop()
            return
        }

        if (Qt.platform.os === "android" && ReflectorClient.voipBackgroundServiceRunning())
            return

        Qt.quit()
    }

    onActiveChanged: {
        if (!active && ReflectorClient.pttActive)
            ReflectorClient.forcePttRelease()
    }

    Connections {
        target: Qt.application

        function onStateChanged() {
            if (Qt.application.state !== Qt.ApplicationActive && ReflectorClient.pttActive)
                ReflectorClient.forcePttRelease()
        }
    }

    Connections {
        target: ReflectorClient

        function onConnectionStatusChanged() {
            if (window.pendingProfileSwitchId === "")
                return

            if (!window.pendingProfileReconnectStarted && ReflectorClient.isDisconnected) {
                const targetProfileId = window.pendingProfileSwitchId
                window.pendingProfileReconnectStarted = true
                window.selectProfile(targetProfileId)
                Qt.callLater(function() {
                    window.connectSelectedProfile()
                })
                return
            }

            if (window.pendingProfileReconnectStarted
                    && (!ReflectorClient.isDisconnected
                        || !ReflectorClient.connectionStatus.startsWith("Disconnected"))) {
                window.pendingProfileSwitchId = ""
                window.pendingProfileSwitchName = ""
                window.pendingProfileReconnectStarted = false
            }
        }

        function onLiveTranscriptionEnabledChanged() {
            saved.liveTranscriptionEnabled = ReflectorClient.liveTranscriptionEnabled
        }
    }

    Connections {
        target: uiMetrics

        function onLiveTranscriptionAllowedChanged() {
            if (!uiMetrics.liveTranscriptionAllowed && ReflectorClient.liveTranscriptionEnabled)
                window.updateLiveTranscriptionEnabled(false)
        }
    }

    BatteryOptimizationDialog {
        id: batteryDialog
    }

    Connections {
        target: BatteryOptimizationHandler

        function onShowBatteryOptimizationInstructions(instructions) {
            batteryDialog.instructionsText = instructions
            batteryDialog.open()
        }
    }

    Binding {
        target: ReflectorClient
        property: "pagerOnlyMode"
        value: saved.pagerOnlyMode
    }

    property var pagerNewAlarmIds: []
    property var pagerSilencedAlarmIds: []

    readonly property var pagerAlarmIds: collectPagerAlarms(false)
    readonly property var pagerRepeatAlarmIds: collectPagerAlarms(true)

    function collectPagerAlarms(requiredOnly) {
        const ids = []
        const messages = PagerClient.inbox || []

        for (let i = 0; i < messages.length; ++i) {
            const m = messages[i]
            const id = String(m.message_id || "")

            if (!id || m.acknowledged_at)
                continue

            if (window.pagerSilencedAlarmIds.indexOf(id) >= 0)
                continue

            if (m.require_ack || (!requiredOnly &&
                    window.pagerNewAlarmIds.indexOf(id) >= 0))
                ids.push(id)
        }

        return ids
    }

    function silencePagerAlarms() {
        window.pagerSilencedAlarmIds =
            window.pagerSilencedAlarmIds.concat(window.pagerAlarmIds)

        window.pagerNewAlarmIds = []
        PagerClient.silenceAlarm()
    }

    Connections {
        target: PagerClient

        function onMessageReceived(message) {
            const id = String(message.message_id || "")

            if (!id)
                return

            window.pagerNewAlarmIds =
                window.pagerNewAlarmIds.concat([id]).slice(-100)

            PagerClient.raiseAlarm(
                String(message.sender || ""),
                saved.pagerAlarmSound,
                saved.pagerAlarmVibration,
                true)

            if (saved.pagerAlarmFlash)
                PagerClient.flashAlarm()

            if (pagerRepeatTimer.running)
                pagerRepeatTimer.restart()
        }

        function onProfileChanged() {
            window.pagerNewAlarmIds = []
            window.pagerSilencedAlarmIds = []
            PagerClient.silenceAlarm()
        }
    }

    Timer {
        id: pagerRepeatTimer

        interval: Math.max(1000, saved.pagerAlarmRepeatSeconds * 1000)
        repeat: true

        running: saved.pagerAlarmRepeatSeconds > 0
            && window.pagerRepeatAlarmIds.length > 0
            && (saved.pagerAlarmSound || saved.pagerAlarmVibration
                || saved.pagerAlarmFlash)

        onTriggered: {
            PagerClient.raiseAlarm(
                "",
                saved.pagerAlarmSound,
                saved.pagerAlarmVibration,
                false)

            if (saved.pagerAlarmFlash)
                PagerClient.flashAlarm()
        }
    }

    Settings {
        id: saved

        property string host: ""
        property string port: ""
        property string callsign: ""
        property string key: ""
        property string talkgroup: ""
        property string profilesJson: "[]"
        property string selectedProfileId: ""
        property string preferredAudioRoute: ""
        property real rxAudioLevelDb: 0.0
        property real txAudioLevelDb: 0.0
        property int txTimeoutSeconds: 175
        property int pttHangTimeMs: 100
        property bool tapToTalkButtonVisible: true
        property bool showReflectorUsers: true
        property bool showFrnUsers: false
        property bool liveTranscriptionEnabled: false
        property bool pagerOnlyMode: false
        property bool pagerAlarmSound: true
        property bool pagerAlarmVibration: true
        property bool pagerAlarmFlash: false
        property int pagerAlarmRepeatSeconds: 60



        // GEO Tracking - lokalna nastavitev tega telefona
        property string geoTrackingMode: "3600"
        property bool geoTrackingUserEnabled: true

        // Talker Watch - lokalne nastavitve tega telefona
        property string talkerWatchJson: "[]"
        property bool talkerWatchBeepEnabled: true

        // Movement Watch - lokalni seznam GEO uporabnikov za spremljanje
        property string movementWatchJson: "[]"
        property bool talkerWatchVibrationEnabled: false
        property bool talkerWatchNotificationEnabled: true

        property string nodeInfoPropertiesJson: "[]"
    }

    ListModel {
        id: profilesModel
    }

    ListModel {
        id: nodeInfoPropertiesModel
    }

    function profilesAsArray() {
        const items = []
        for (let i = 0; i < profilesModel.count; ++i)
            items.push(ProfileUtils.copyProfile(profilesModel.get(i)))
        return items
    }

    function nodeInfoPropertiesAsArray() {
        const items = []
        for (let i = 0; i < nodeInfoPropertiesModel.count; ++i) {
            const entry = nodeInfoPropertiesModel.get(i)
            items.push({
                key: entry.propertyKey,
                value: entry.propertyValue
            })
        }
        return items
    }

    function isReservedNodeInfoKey(key) {
        const normalizedKey = ProfileUtils.trimmedText(key).toLowerCase()
        if (normalizedKey === "")
            return false

        for (let i = 0; i < nodeInfoReservedKeys.length; ++i) {
            if (String(nodeInfoReservedKeys[i]).toLowerCase() === normalizedKey)
                return true
        }

        return false
    }

    function effectiveNodeInfoProperties() {
        const items = []
        const existingIndexByKey = {}

        for (let i = 0; i < nodeInfoPropertiesModel.count; ++i) {
            const entry = nodeInfoPropertiesModel.get(i)
            const key = ProfileUtils.trimmedText(entry.propertyKey)
            const value = ProfileUtils.trimmedText(entry.propertyValue)
            const normalizedKey = key.toLowerCase()
            if (key === "" || value === "" || isReservedNodeInfoKey(key))
                continue

            if (Object.prototype.hasOwnProperty.call(existingIndexByKey, normalizedKey)) {
                items[existingIndexByKey[normalizedKey]] = {
                    key: key,
                    value: value
                }
                continue
            }

            existingIndexByKey[normalizedKey] = items.length
            items.push({
                key: key,
                value: value
            })
        }

        return items
    }

    function rebuildNodeInfoPropertiesModel(entries) {
        nodeInfoPropertiesModel.clear()
        for (let i = 0; i < entries.length; ++i) {
            const entry = entries[i]
            nodeInfoPropertiesModel.append({
                propertyKey: entry && entry.key !== undefined ? String(entry.key) : "",
                propertyValue: entry && entry.value !== undefined ? String(entry.value) : ""
            })
        }
    }

    function persistNodeInfoProperties() {
        saved.nodeInfoPropertiesJson = JSON.stringify(nodeInfoPropertiesAsArray())
        ReflectorClient.setCustomNodeInfoEntries(effectiveNodeInfoProperties())
    }

    function loadNodeInfoProperties() {
        const loadedEntries = []
        const rawJson = ProfileUtils.trimmedText(saved.nodeInfoPropertiesJson)

        if (rawJson !== "") {
            try {
                const parsed = JSON.parse(rawJson)
                if (Array.isArray(parsed)) {
                    for (let i = 0; i < parsed.length; ++i) {
                        const entry = parsed[i]
                        if (!entry || typeof entry !== "object")
                            continue

                        loadedEntries.push({
                            key: entry.key !== undefined ? String(entry.key) : "",
                            value: entry.value !== undefined ? String(entry.value) : ""
                        })
                    }
                }
            } catch (error) {
                console.warn("Failed to parse saved node info properties", error)
            }
        }

        rebuildNodeInfoPropertiesModel(loadedEntries)
        persistNodeInfoProperties()
    }

    function addNodeInfoProperty() {
        nodeInfoPropertiesModel.append({
            propertyKey: "",
            propertyValue: ""
        })
        persistNodeInfoProperties()
    }

    function updateNodeInfoProperty(index, key, value) {
        if (index < 0 || index >= nodeInfoPropertiesModel.count)
            return

        nodeInfoPropertiesModel.set(index, {
            propertyKey: key,
            propertyValue: value
        })
        persistNodeInfoProperties()
    }

    function deleteNodeInfoProperty(index) {
        if (index < 0 || index >= nodeInfoPropertiesModel.count)
            return

        nodeInfoPropertiesModel.remove(index)
        persistNodeInfoProperties()
    }

    function findProfileIndexById(profileId) {
        for (let i = 0; i < profilesModel.count; ++i) {
            if (profilesModel.get(i).profileId === profileId)
                return i
        }

        return -1
    }

    function refreshSelectedProfile() {
        const selectedIndex = findProfileIndexById(selectedProfileId)
        selectedProfile = selectedIndex >= 0 ? ProfileUtils.copyProfile(profilesModel.get(selectedIndex)) : null
        persistLegacySelection()
    }

    function persistLegacySelection() {
        if (selectedProfile) {
            saved.host = selectedProfile.host
            saved.port = String(selectedProfile.port)
            saved.callsign = selectedProfile.callsign
            saved.key = selectedProfile.authKey
            saved.talkgroup = String(selectedProfile.talkgroup)
        } else {
            saved.host = ""
            saved.port = ""
            saved.callsign = ""
            saved.key = ""
            saved.talkgroup = ""
        }
    }

    function persistProfiles() {
        saved.profilesJson = JSON.stringify(profilesAsArray())
        saved.selectedProfileId = selectedProfileId
        persistLegacySelection()
    }

    function rebuildProfilesModel(profiles) {
        profilesModel.clear()
        for (let i = 0; i < profiles.length; ++i)
            profilesModel.append(ProfileUtils.copyProfile(profiles[i]))
    }

    function ensureValidSelection(preferredId) {
        let nextId = ProfileUtils.trimmedText(preferredId)

        if (findProfileIndexById(nextId) < 0)
            nextId = ProfileUtils.trimmedText(selectedProfileId)
        if (findProfileIndexById(nextId) < 0)
            nextId = ProfileUtils.trimmedText(saved.selectedProfileId)
        if (findProfileIndexById(nextId) < 0 && profilesModel.count > 0)
            nextId = profilesModel.get(0).profileId
        if (findProfileIndexById(nextId) < 0)
            nextId = ""

        if (nextId !== selectedProfileId)
            selectedProfileId = nextId
        else
            refreshSelectedProfile()
    }

    function migratedLegacyProfile() {
        if (ProfileUtils.trimmedText(saved.host) === ""
                || ProfileUtils.trimmedText(saved.callsign) === ""
                || ProfileUtils.trimmedText(saved.key) === ""
                || ProfileUtils.trimmedText(saved.talkgroup) === "") {
            return null
        }

        return ProfileUtils.normalizeProfile({
            profileId: "",
            name: ProfileUtils.trimmedText(saved.host),
            host: saved.host,
            port: saved.port,
            callsign: saved.callsign,
            authKey: saved.key,
            talkgroup: saved.talkgroup
        }, qsTr("Imported Server"))
    }

    function loadProfiles() {
        const loadedProfiles = []
        const rawJson = ProfileUtils.trimmedText(saved.profilesJson)

        if (rawJson !== "") {
            try {
                const parsed = JSON.parse(rawJson)
                if (Array.isArray(parsed)) {
                    for (let i = 0; i < parsed.length; ++i) {
                        const normalized = ProfileUtils.normalizeProfile(parsed[i], qsTr("Server %1").arg(i + 1))
                        if (normalized)
                            loadedProfiles.push(normalized)
                    }
                }
            } catch (error) {
                console.warn("Failed to parse saved profiles", error)
            }
        }

        if (loadedProfiles.length === 0) {
            const migrated = migratedLegacyProfile()
            if (migrated)
                loadedProfiles.push(migrated)
        }

        rebuildProfilesModel(loadedProfiles)
        ensureValidSelection(saved.selectedProfileId)
        persistProfiles()
    }

    function createProfileSeed() {
        return {
            profileId: "",
            name: "",
            host: "",
            port: 5300,
            callsign: selectedProfile ? selectedProfile.callsign : "",
            authKey: "",
            talkgroup: selectedProfile ? selectedProfile.talkgroup : 9,
            monitoredTalkgroups: selectedProfile ? selectedProfile.monitoredTalkgroups : "",
            tgSelectTimeout: selectedProfile ? selectedProfile.tgSelectTimeout : 30
        }
    }

    function upsertProfile(profileData, editIndex) {
        const normalized = ProfileUtils.normalizeProfile(profileData, qsTr("Server"))
        if (!normalized)
            return false

        if (editIndex >= 0 && editIndex < profilesModel.count) {
            normalized.profileId = profilesModel.get(editIndex).profileId
            profilesModel.set(editIndex, normalized)
        } else {
            profilesModel.append(normalized)
            if (ReflectorClient.isDisconnected || selectedProfileId === "")
                selectedProfileId = normalized.profileId
        }

        ensureValidSelection(selectedProfileId)
        persistProfiles()

        if (!ReflectorClient.isDisconnected && normalized.profileId === selectedProfileId)
            ReflectorClient.updateProfileConfiguration(normalized.talkgroup,
                                                      normalized.monitoredTalkgroups,
                                                      normalized.tgSelectTimeout)

        return true
    }

    function requestDeleteProfile(index) {
        if (index < 0 || index >= profilesModel.count)
            return

        pendingDeleteIndex = index
        pendingDeleteName = profilesModel.get(index).name
        deleteProfileDialog.open()
    }

    function deleteProfile(index) {
        if (index < 0 || index >= profilesModel.count)
            return

        const removedProfileId = profilesModel.get(index).profileId
        const fallbackId = removedProfileId === selectedProfileId && profilesModel.count > 1
                ? profilesModel.get(index === 0 ? 1 : index - 1).profileId
                : selectedProfileId

        profilesModel.remove(index)

        if (removedProfileId === selectedProfileId)
            selectedProfileId = fallbackId

        ensureValidSelection(selectedProfileId)
        persistProfiles()
    }

    function selectProfile(profileId) {
        if (ProfileUtils.trimmedText(profileId) === "")
            return
        if (!ReflectorClient.isDisconnected && profileId !== selectedProfileId)
            return

        selectedProfileId = profileId
        ensureValidSelection(profileId)
        persistProfiles()
    }

    function requestProfileActivation(profileId) {
        if (ProfileUtils.trimmedText(profileId) === "" || profileId === selectedProfileId)
            return
        if (pendingProfileSwitchId !== "")
            return

        const targetIndex = findProfileIndexById(profileId)
        if (targetIndex < 0)
            return

        if (ReflectorClient.isDisconnected) {
            selectProfile(profileId)
            return
        }

        pendingProfileSwitchId = profileId
        pendingProfileSwitchName = profilesModel.get(targetIndex).name
        pendingProfileReconnectStarted = false
        ReflectorClient.disconnectFromServer()
    }

    function updateProfileTalkgroup(profileId, talkgroup) {
        const profileIndex = findProfileIndexById(profileId)
        if (profileIndex < 0)
            return false

        const updatedProfile = ProfileUtils.copyProfile(profilesModel.get(profileIndex))
        updatedProfile.talkgroup = ProfileUtils.normalizeTalkgroup(talkgroup)
        profilesModel.set(profileIndex, updatedProfile)

        if (profileId === selectedProfileId)
            refreshSelectedProfile()

        if (profileId === selectedProfileId && !ReflectorClient.isDisconnected)
            ReflectorClient.updateProfileConfiguration(updatedProfile.talkgroup,
                                                      updatedProfile.monitoredTalkgroups,
                                                      updatedProfile.tgSelectTimeout)

        persistProfiles()
        return true
    }

    function liveTalkgroup() {
        if (!selectedProfile)
            return 0

        if (ReflectorClient.isDisconnected)
            return selectedProfile.talkgroup

        return ReflectorClient.selectedTalkgroup
    }

    function availableTalkgroups() {
        const talkgroups = []

        function addTalkgroup(value) {
            if (value === undefined || value === null || value === "")
                return

            const normalized = ProfileUtils.normalizeTalkgroup(value)
            if (talkgroups.indexOf(normalized) < 0)
                talkgroups.push(normalized)
        }

        if (selectedProfile) {
            addTalkgroup(liveTalkgroup())
            addTalkgroup(selectedProfile.talkgroup)

            const configuredMonitored = ProfileUtils.monitoredTalkgroupsNumbers(selectedProfile.monitoredTalkgroups)
            for (let i = 0; i < configuredMonitored.length; ++i)
                addTalkgroup(configuredMonitored[i])
        }

        const liveMonitored = ReflectorClient.monitoredTalkgroups || []
        for (let i = 0; i < liveMonitored.length; ++i)
            addTalkgroup(liveMonitored[i])

        return talkgroups
    }

    function applyTalkgroupSelection(talkgroup, persistDefault) {
        if (!selectedProfile)
            return

        const normalized = ProfileUtils.normalizeTalkgroup(talkgroup)

        if (ReflectorClient.isDisconnected || persistDefault)
            updateProfileTalkgroup(selectedProfile.profileId, normalized)

        if (!ReflectorClient.isDisconnected)
            ReflectorClient.selectTalkgroup(normalized)
    }

    function connectSelectedProfile() {
        if (!selectedProfile || !ProfileUtils.isProfileComplete(selectedProfile))
            return

        ReflectorClient.updateProfileConfiguration(
            selectedProfile.talkgroup,
            selectedProfile.monitoredTalkgroups,
            selectedProfile.tgSelectTimeout
        )

        ReflectorClient.ensurePortalAccess(
            selectedProfile.callsign,
            selectedProfile.authKey
        )

        ReflectorClient.connectToServer(
            selectedProfile.host,
            selectedProfile.port,
            selectedProfile.authKey,
            selectedProfile.callsign,
            selectedProfile.talkgroup,
            selectedProfile.monitoredTalkgroups,
            selectedProfile.tgSelectTimeout
        )
    }

    function shutdownApplication() {
        ReflectorClient.shutdownApplication()
    }

    function profileEndpoint(profile) {
        return profile ? profile.host + ":" + profile.port : ""
    }

    function profileMeta(profile) {
        if (!profile)
            return ""

        const monitoredSummary = ProfileUtils.monitoredTalkgroupsSummary(profile.monitoredTalkgroups)
        return monitoredSummary.length > 0
                ? qsTr("Callsign %1 | TG %2 | Idle timeout %3s | Monitors %4")
                    .arg(profile.callsign)
                    .arg(profile.talkgroup)
                    .arg(profile.tgSelectTimeout)
                    .arg(monitoredSummary)
                : qsTr("Callsign %1 | TG %2 | Idle timeout %3s")
                    .arg(profile.callsign)
                    .arg(profile.talkgroup)
                    .arg(profile.tgSelectTimeout)
    }

    function updatePreferredAudioRoute(routeId) {
        const normalizedRoute = ProfileUtils.trimmedText(routeId) === "" ? "speaker" : routeId
        saved.preferredAudioRoute = normalizedRoute
        ReflectorClient.setPreferredAudioRoute(normalizedRoute)
    }

    function clampRxAudioLevelDb(levelDb) {
        const numericLevel = Number(levelDb)
        if (Number.isNaN(numericLevel))
            return minRxAudioLevelDb

        return Math.max(minRxAudioLevelDb, Math.min(maxRxAudioLevelDb, numericLevel))
    }

    function clampTxAudioLevelDb(levelDb) {
        const numericLevel = Number(levelDb)
        if (Number.isNaN(numericLevel))
            return 0.0
        return Math.max(minTxAudioLevelDb, Math.min(maxTxAudioLevelDb, numericLevel))
    }

    function updateRxAudioLevel(levelDb) {
        const normalizedLevel = clampRxAudioLevelDb(levelDb)
        saved.rxAudioLevelDb = normalizedLevel
        ReflectorClient.setRxAudioLevelDb(normalizedLevel)
    }

    function updateTxAudioLevel(levelDb) {
        const normalizedLevel = clampTxAudioLevelDb(levelDb)
        saved.txAudioLevelDb = normalizedLevel
        ReflectorClient.setTxAudioLevelDb(normalizedLevel)
    }

    function normalizeTxTimeoutSeconds(seconds) {
        const numericValue = Number(seconds)
        if (!Number.isFinite(numericValue) || !Number.isInteger(numericValue) || numericValue <= 0)
            return 175
        return numericValue
    }

    function updateTxTimeoutSeconds(seconds) {
        const normalizedSeconds = normalizeTxTimeoutSeconds(seconds)
        saved.txTimeoutSeconds = normalizedSeconds
        ReflectorClient.setTxTimeoutSeconds(normalizedSeconds)
    }

    function normalizePttHangTimeMs(milliseconds) {
        const numericValue = Number(milliseconds)
        if (!Number.isFinite(numericValue) || !Number.isInteger(numericValue) || numericValue < 0)
            return 100
        return Math.min(numericValue, 1000)
    }

    function updatePttHangTimeMs(milliseconds) {
        const normalizedMilliseconds = normalizePttHangTimeMs(milliseconds)
        saved.pttHangTimeMs = normalizedMilliseconds
        ReflectorClient.setPttHangTimeMs(normalizedMilliseconds)
    }

    function updateTapToTalkButtonVisible(visible) {
        saved.tapToTalkButtonVisible = !!visible
    }

    function updateShowReflectorUsers(visible) {
        saved.showReflectorUsers = !!visible
    }

    function updateShowFrnUsers(visible) {
        saved.showFrnUsers = !!visible
    }

    function updateLiveTranscriptionEnabled(enabled) {
        const allowLiveTranscription = uiMetrics.liveTranscriptionAllowed
        const normalizedEnabled = allowLiveTranscription && !!enabled
        ReflectorClient.setLiveTranscriptionEnabled(normalizedEnabled)
        if (!normalizedEnabled)
            saved.liveTranscriptionEnabled = false
    }

    Component.onCompleted: {
        loadProfiles()
        loadNodeInfoProperties()

        const savedAudioRoute = ProfileUtils.trimmedText(saved.preferredAudioRoute)
        if (savedAudioRoute !== "") {
            Qt.callLater(function() {
                ReflectorClient.setPreferredAudioRoute(savedAudioRoute)
            })
        }

        Qt.callLater(function() {
            window.updateRxAudioLevel(saved.rxAudioLevelDb)
            window.updateTxAudioLevel(saved.txAudioLevelDb)
            window.updateTxTimeoutSeconds(saved.txTimeoutSeconds)
            window.updatePttHangTimeMs(saved.pttHangTimeMs)
            window.updateLiveTranscriptionEnabled(saved.liveTranscriptionEnabled)

            if (saved.pagerOnlyMode
                    && window.selectedProfile
                    && stackView.depth === 1) {
                stackView.push(pagerPageComponent)
            }
        })
    }

    onSelectedProfileIdChanged: {
        refreshSelectedProfile()
        saved.selectedProfileId = selectedProfileId
    }

    Dialog {
        id: deleteProfileDialog

        modal: true
        padding: 20
        title: qsTr("Delete Profile")
        x: Math.round((window.width - width) / 2)
        y: Math.round((window.height - height) / 2)
        width: Math.min(window.width - 32, 320)
        standardButtons: Dialog.Ok | Dialog.Cancel

        onAccepted: {
            window.deleteProfile(window.pendingDeleteIndex)
            window.pendingDeleteIndex = -1
            window.pendingDeleteName = ""
        }

        onRejected: {
            window.pendingDeleteIndex = -1
            window.pendingDeleteName = ""
        }

        contentItem: Label {
            width: deleteProfileDialog.width - 40
            text: qsTr("Delete \"%1\"?").arg(window.pendingDeleteName)
            wrapMode: Text.WordWrap
        }
    }

    StackView {
        id: stackView

        anchors.fill: parent
        initialItem: homePageComponent
    }

    QuickProfileDialog {
        id: quickProfileDialog

        profilesModel: profilesModel
        selectedProfileId: window.selectedProfileId
        connected: !ReflectorClient.isDisconnected
        busy: window.pendingProfileSwitchId !== ""
        busyProfileId: window.pendingProfileSwitchId

        onProfileChosen: profileId => window.requestProfileActivation(profileId)
    }

    QuickTalkgroupDialog {
        id: quickTalkgroupDialog

        profileName: window.selectedProfile ? window.selectedProfile.name : ""
        connected: !ReflectorClient.isDisconnected
        defaultTalkgroup: window.selectedProfile ? window.selectedProfile.talkgroup : 9
        currentTalkgroup: window.liveTalkgroup()
        availableTalkgroups: window.availableTalkgroups()

        onTalkgroupChosen: (talkgroup, persistDefault) => {
            window.applyTalkgroupSelection(talkgroup, persistDefault)
        }
    }

    Component {
        id: homePageComponent

        HomePage {
            uiMetrics: uiMetrics
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            surfaceColor: window.surfaceColor
            borderColor: window.borderColor
            reflectorClient: ReflectorClient
            selectedProfile: window.selectedProfile
            profilesCount: profilesModel.count
            selectedProfileEndpoint: window.profileEndpoint(window.selectedProfile)
            selectedProfileMeta: window.profileMeta(window.selectedProfile)
            canConnect: window.selectedProfile && ProfileUtils.isProfileComplete(window.selectedProfile)
            currentTalkgroup: window.liveTalkgroup()
            canSwitchProfile: !!window.selectedProfile
                              && profilesModel.count > 1
                              && window.pendingProfileSwitchId === ""
                              && !ReflectorClient.pttActive
                              && (ReflectorClient.isDisconnected
                                  || ReflectorClient.connectionStatus.startsWith("Connected"))
            canSwitchTalkgroup: !!window.selectedProfile
                                && window.pendingProfileSwitchId === ""
                                && !ReflectorClient.pttActive
                                && (ReflectorClient.isDisconnected
                                    || ReflectorClient.connectionStatus.startsWith("Connected"))
            profileSwitchInProgress: window.pendingProfileSwitchId !== ""
            pendingProfileName: window.pendingProfileSwitchName
            rxMeterLevel: ReflectorClient.rxMeterLevel
            rxMeterPeakLevel: ReflectorClient.rxMeterPeakLevel
            txMeterLevel: ReflectorClient.txMeterLevel
            txMeterPeakLevel: ReflectorClient.txMeterPeakLevel
            tapToTalkButtonVisible: saved.tapToTalkButtonVisible
            showReflectorUsers: saved.showReflectorUsers
            showFrnUsers: saved.showFrnUsers

            talkerWatchJson: saved.talkerWatchJson
            talkerWatchBeepEnabled: saved.talkerWatchBeepEnabled
            talkerWatchVibrationEnabled: saved.talkerWatchVibrationEnabled
            talkerWatchNotificationEnabled:
                saved.talkerWatchNotificationEnabled

            onOpenSettingsRequested: stackView.push(settingsPageComponent)
            onOpenAdminRequested: stackView.push(adminPageComponent)
            onOpenMapRequested: stackView.push(mapPageComponent)
            pagerUnreadCount: PagerClient.unreadCount

            onOpenDigitalModesRequested: stackView.push(digitalModesPageComponent)
            onOpenPagerRequested: stackView.push(pagerPageComponent)
            onOpenProfileSwitcherRequested: quickProfileDialog.open()
            onOpenTalkgroupSwitcherRequested: quickTalkgroupDialog.open()
            onConnectRequested: window.connectSelectedProfile()
            onDisconnectRequested: ReflectorClient.disconnectFromServer()
            onShutdownRequested: window.shutdownApplication()
            onPttRequested: ReflectorClient.togglePtt()

            onTalkerWatchSettingsChanged:
                (watchJson,
                 beepEnabled,
                 vibrationEnabled,
                 notificationEnabled) => {
                    saved.talkerWatchJson = watchJson
                    saved.talkerWatchBeepEnabled = beepEnabled
                    saved.talkerWatchVibrationEnabled = vibrationEnabled
                    saved.talkerWatchNotificationEnabled =
                        notificationEnabled
                }

            onTalkerWatchTriggered:
                (callsign, display, room, talkgroup) => {
                    ReflectorClient.notifyTalkerWatch(
                        callsign,
                        display,
                        room,
                        talkgroup,
                        saved.talkerWatchBeepEnabled,
                        saved.talkerWatchVibrationEnabled,
                        saved.talkerWatchNotificationEnabled)
                }
        }
    }

    Component {
        id: pagerPageComponent

        PagerPage {
            pager: PagerClient
            pagerOnlyMode: saved.pagerOnlyMode
            alarmCount: window.pagerAlarmIds.length
            alarmSound: saved.pagerAlarmSound
            alarmVibration: saved.pagerAlarmVibration
            alarmFlash: saved.pagerAlarmFlash

            onAlarmFlashRequested: function(enabled) {
                saved.pagerAlarmFlash = enabled
            }
            alarmRepeatSeconds: saved.pagerAlarmRepeatSeconds

            onAlarmSoundRequested: function(enabled) {
                saved.pagerAlarmSound = enabled
            }
            onAlarmVibrationRequested: function(enabled) {
                saved.pagerAlarmVibration = enabled
            }
            onAlarmRepeatRequested: function(seconds) {
                saved.pagerAlarmRepeatSeconds = seconds
            }
            onSilenceAlarmsRequested: window.silencePagerAlarms()

            onPagerOnlyModeRequested: function(enabled) {
                saved.pagerOnlyMode = enabled
            }


            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom

            onBackRequested: stackView.pop()
        }
    }

    Component {
        id: digitalModesPageComponent

        DigitalModesPage {
            reflectorClient: ReflectorClient
            profileCallsign: window.selectedProfile && window.selectedProfile.callsign
                ? window.selectedProfile.callsign : ""
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            surfaceColor: window.surfaceColor
            borderColor: window.borderColor

            onBackRequested: stackView.pop()
        }
    }

    Component {
        id: mapPageComponent

        MapPage {
            uiMetrics: uiMetrics
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            surfaceColor: window.surfaceColor
            borderColor: window.borderColor
            accentColor: window.accentColor
            reflectorClient: ReflectorClient
            trackingEnabled: window.geoTrackingEnabled
            trackingAdminAllowed: window.geoAdminAllowed
            trackingMode: saved.geoTrackingMode
            movementIcon: window.geoMovementIcon
            movementWatchJson: saved.movementWatchJson

            onTrackingModeRequested: mode => {
                saved.geoTrackingMode = mode
            }

            onMovementWatchSettingsChanged: watchJson => {
                saved.movementWatchJson = watchJson
            }

            onTrackingRequested: enabled => {
                saved.geoTrackingUserEnabled = enabled

                if (!window.geoAdminAllowed) {
                    window.geoTrackingEnabled = false
                    TrackStore.stopSession()
                    return
                }

                if (enabled) {
                    const sessionId =
                        TrackStore.startSession(
                            saved.geoTrackingMode)

                    if (!sessionId) {
                        window.geoTrackingEnabled = false
                        return
                    }

                    window.geoLastTrackPointMs = 0
                    window.geoLastPortalUpdateMs = 0
                    window.geoLastPositionStationary = true
                    window.geoStationarySinceMs = 0
                    window.geoLastTrackCoordinate = null
                    window.geoTrackingEnabled = true
                } else {
                    window.geoTrackingEnabled = false
                    window.geoLastTrackPointMs = 0
                    window.geoLastPortalUpdateMs = 0
                    window.geoLastPositionStationary = true
                    window.geoStationarySinceMs = 0
                    window.geoLastTrackCoordinate = null
                    TrackStore.stopSession()
                }
            }

            onBackRequested: stackView.pop()
        }
    }

    Component {
        id: adminPageComponent

        AdminPage {
            uiMetrics: uiMetrics
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            surfaceColor: window.surfaceColor
            borderColor: window.borderColor
            accentColor: window.accentColor
            portalCapabilities: ReflectorClient.portalCapabilities

            onBackRequested: stackView.pop()
            onUsersRequested: stackView.push(adminUsersPageComponent)
            onGroupsRequested: stackView.push(adminGroupsPageComponent)
            onSourcesRequested: stackView.push(adminSourcesPageComponent)
            onDevicesRequested: stackView.push(adminDevicesPageComponent)
            onGeoRequested: stackView.push(adminGeoPageComponent)
        }
    }

    Component {
        id: adminGeoPageComponent

        AdminGeoPage {
            uiMetrics: uiMetrics
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            reflectorClient: ReflectorClient

            onBackRequested: stackView.pop()
        }
    }

    Component {
        id: adminDevicesPageComponent

        AdminDevicesPage {
            uiMetrics: uiMetrics
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            reflectorClient: ReflectorClient

            onBackRequested: stackView.pop()
        }
    }

    Component {
        id: adminSourcesPageComponent

        AdminSourcesPage {
            uiMetrics: uiMetrics
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            reflectorClient: ReflectorClient

            onBackRequested: stackView.pop()
        }
    }

    Component {
        id: adminGroupsPageComponent

        AdminGroupsPage {
            uiMetrics: uiMetrics
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            reflectorClient: ReflectorClient

            onBackRequested: stackView.pop()
        }
    }

    Component {
        id: adminUsersPageComponent

        AdminUsersPage {
            uiMetrics: uiMetrics
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            accentColor: window.accentColor
            reflectorClient: ReflectorClient

            onBackRequested: stackView.pop()
        }
    }

    Component {
        id: settingsPageComponent

        SettingsPage {
            uiMetrics: uiMetrics
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            surfaceColor: window.surfaceColor
            tintedSurfaceColor: window.tintedSurfaceColor
            borderColor: window.borderColor
            accentColor: window.accentColor
            reflectorClient: ReflectorClient
            profilesModel: profilesModel
            nodeInfoReadOnlyEntries: ReflectorClient.nodeInfoReadOnlyEntries
            nodeInfoReservedKeys: window.nodeInfoReservedKeys
            nodeInfoPropertiesModel: nodeInfoPropertiesModel
            selectedProfileId: window.selectedProfileId
            profileSwitchInProgress: window.pendingProfileSwitchId !== ""
            availableAudioRoutes: ReflectorClient.availableAudioRoutes
            currentAudioRoute: ReflectorClient.currentAudioRoute
            preferredAudioRoute: ReflectorClient.preferredAudioRoute
            rxAudioLevelDb: ReflectorClient.rxAudioLevelDb
            txAudioLevelDb: ReflectorClient.txAudioLevelDb
            txTimeoutSeconds: ReflectorClient.txTimeoutSeconds
            pttHangTimeMs: ReflectorClient.pttHangTimeMs
            tapToTalkButtonVisible: saved.tapToTalkButtonVisible
            showReflectorUsers: saved.showReflectorUsers
            showFrnUsers: saved.showFrnUsers

            onBackRequested: stackView.pop()
            onAddProfileRequested: {
                stackView.push(profileEditorPageComponent, {
                    editIndex: -1,
                    draftProfile: window.createProfileSeed()
                })
            }
            onSelectProfileRequested: profileId => window.requestProfileActivation(profileId)
            onEditProfileRequested: (editIndex, draftProfile) => {
                stackView.push(profileEditorPageComponent, {
                    editIndex: editIndex,
                    draftProfile: draftProfile
                })
            }
            onDeleteProfileRequested: editIndex => window.requestDeleteProfile(editIndex)
            onAudioRouteRequested: routeId => window.updatePreferredAudioRoute(routeId)
            onRxAudioLevelRequested: levelDb => window.updateRxAudioLevel(levelDb)
            onTxAudioLevelRequested: levelDb => window.updateTxAudioLevel(levelDb)
            onTxTimeoutSecondsRequested: seconds => window.updateTxTimeoutSeconds(seconds)
            onPttHangTimeMsRequested: milliseconds => window.updatePttHangTimeMs(milliseconds)
            onTapToTalkButtonVisibleRequested: visible => window.updateTapToTalkButtonVisible(visible)
            onShowReflectorUsersRequested: visible => window.updateShowReflectorUsers(visible)
            onShowFrnUsersRequested: visible => window.updateShowFrnUsers(visible)
            onHardwarePttEnabledRequested: enabled => ReflectorClient.setHardwarePttEnabled(enabled)
            onLearnedHardwarePttKeyCodeRequested: keyCode => ReflectorClient.setLearnedHardwarePttKeyCode(keyCode)
            onClearLearnedHardwarePttKeyCodeRequested: ReflectorClient.clearLearnedHardwarePttKeyCode()
            onLiveTranscriptionEnabledRequested: enabled => window.updateLiveTranscriptionEnabled(enabled)
            onTranscriptionLanguageDownloadRequested: languageTag => ReflectorClient.downloadTranscriptionModel(languageTag)
            onTranscriptionLanguageSettingsRequested: ReflectorClient.openTranscriptionSettings()
            onAddNodeInfoPropertyRequested: window.addNodeInfoProperty()
            onUpdateNodeInfoPropertyRequested: (index, key, value) => window.updateNodeInfoProperty(index, key, value)
            onDeleteNodeInfoPropertyRequested: index => window.deleteNodeInfoProperty(index)
            onBatteryOptimizationRequested: BatteryOptimizationHandler.requestBatteryOptimizationInstructions()
        }
    }

    Component {
        id: profileEditorPageComponent

        ProfileEditorPage {
            contentPadding: window.contentPadding
            safeAreaTop: window.SafeArea.margins.top
            safeAreaLeft: window.SafeArea.margins.left
            safeAreaRight: window.SafeArea.margins.right
            safeAreaBottom: window.SafeArea.margins.bottom
            surfaceColor: window.surfaceColor
            borderColor: window.borderColor

            onBackRequested: stackView.pop()
            onSaveRequested: (editIndex, profileData) => {
                if (window.upsertProfile(profileData, editIndex))
                    stackView.pop()
            }
        }
    }
}
