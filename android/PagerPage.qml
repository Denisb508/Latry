pragma ComponentBehavior: Bound

import QtQuick
import QtQuick.Controls
import QtQuick.Layouts

Page {
    id: page

    property bool pagerOnlyMode: false
    property int alarmCount: 0
    property bool alarmSound: true
    property bool alarmVibration: true
    property bool alarmFlash: false
    signal alarmFlashRequested(bool enabled)
    property int alarmRepeatSeconds: 60

    signal alarmSoundRequested(bool enabled)
    signal alarmVibrationRequested(bool enabled)
    signal alarmRepeatRequested(int seconds)
    signal silenceAlarmsRequested()

    signal pagerOnlyModeRequested(bool enabled)

    palette.window: "#081421"
    palette.windowText: "#e1f4ff"
    palette.base: "#102632"
    palette.text: "#e1f4ff"
    palette.button: "#183543"
    palette.buttonText: "#e1f4ff"
    palette.highlight: "#40deed"
    palette.highlightedText: "#081421"

    background: Rectangle {
        color: "#081421"
    }

    required property var pager
    required property real contentPadding
    required property real safeAreaTop
    required property real safeAreaLeft
    required property real safeAreaRight
    required property real safeAreaBottom

    property int preferredTg: 0
    property string replyToMessageId: ""
    property string replySender: ""
    property int replyTg: 0

    readonly property bool replying: replyToMessageId.length > 0

    readonly property int selectedTg:
        page.replying
        ? (page.talkgroupIndex(page.replyTg) >= 0 ? page.replyTg : 0)
        : (tgCombo.currentIndex >= 0
           && tgCombo.currentIndex < pager.sendTalkgroups.length
           ? Number(pager.sendTalkgroups[tgCombo.currentIndex]) : 0)

    readonly property string sendMode:
        page.replying ? "individual"
        : modeCombo.currentIndex === 2 ? "cq"
        : modeCombo.currentIndex === 1 ? "group" : "individual"

    readonly property string bridgeRoomNames: {
        const routes = page.pager.forwardBridges || []
        const names = []
        for (let i = 0; i < routes.length; ++i) {
            if (Number(routes[i].tg) === page.selectedTg)
                names.push(String(routes[i].protocol).toUpperCase()
                    + " " + String(routes[i].source_room))
        }
        return names.join(", ")
    }

    readonly property bool bridgeForwardAvailable:
        !page.replying && page.sendMode === "cq"
        && page.bridgeRoomNames.length > 0

    readonly property bool bridgeForwardSelected:
        page.bridgeForwardAvailable && bridgeForwardCheck.checked

    function resetBridgeForwarding() {
        if (bridgeForwardCheck)
            bridgeForwardCheck.checked = false
    }

    onSelectedTgChanged: resetBridgeForwarding()
    onSendModeChanged: resetBridgeForwarding()
    onBridgeRoomNamesChanged: resetBridgeForwarding()

    signal backRequested()

    function talkgroupIndex(tg) {
        const tgs = page.pager.sendTalkgroups || []
        for (let i = 0; i < tgs.length; ++i) {
            if (Number(tgs[i]) === Number(tg))
                return i
        }
        return -1
    }

    function pickTalkgroup() {
        const tgs = page.pager.sendTalkgroups || []

        if (page.replying) {
            tgCombo.currentIndex = page.talkgroupIndex(page.replyTg)
            return
        }

        let index = page.talkgroupIndex(page.preferredTg)

        if (index < 0)
            index = page.talkgroupIndex(page.pager.activeTalkgroup)

        if (index < 0)
            index = page.talkgroupIndex(327)

        if (index < 0)
            index = page.talkgroupIndex(32799)

        tgCombo.currentIndex = index >= 0 ? index : (tgs.length ? 0 : -1)

        page.pager.refreshOnline(page.selectedTg)
    }

    function canReply(message) {
        return message != null
            && String(message.message_id || "").length > 0
            && String(message.sender || "").length > 0
            && page.talkgroupIndex(message.tg) >= 0
    }

    function prepareReply(message) {
        if (page.pager.sendBusy || !page.canReply(message))
            return

        page.replyTg = Number(message.tg)
        page.replySender = String(message.sender)
        page.replyToMessageId = String(message.message_id)

        tgCombo.currentIndex = page.talkgroupIndex(page.replyTg)
        modeCombo.currentIndex = 0
        recipients.text = page.replySender

        messageInput.text = ""

        tabs.currentIndex = 0

        messageInput.forceActiveFocus()
    }

    function beginReply(message) {
        if (page.pager.sendBusy || !page.canReply(message))
            return

        if (messageInput.text.trim().length > 0) {
            replaceDraftConfirm.pendingMessage = message
            replaceDraftConfirm.open()
            return
        }

        page.prepareReply(message)
    }

    function clearReply() {
        const wasReply = page.replying
        page.replyToMessageId = ""
        page.replySender = ""
        page.replyTg = 0

        if (wasReply)
            recipients.text = ""
    }

    function recipientStatusLabel(status) {
        switch (String(status)) {
        case "queued": return qsTr("Waiting for connection")
        case "pending_delivery": return qsTr("Awaiting delivery")
        case "delivered": return qsTr("Delivered")
        case "acknowledged": return qsTr("Confirmed")
        case "replied": return qsTr("Replied")
        default: return qsTr("Unknown")
        }
    }

    function recipientStatusTime(message) {
        const time = message.replied_at || message.acknowledged_at
            || message.delivered_at || message.released_at

        return time ? String(time) + " UTC" : ""
    }

    function performSend() {
        page.forceActiveFocus()
        Qt.inputMethod.hide()

        page.pager.sendMessageWithBridgeOptions(
            page.selectedTg,
            page.sendMode,
            page.replying ? page.replySender : recipients.text,
            messageInput.text,
            deliveryCheck.checked,
            ackCheck.checked,
            page.replyToMessageId,
            page.bridgeForwardSelected
        )
    }

    Component.onCompleted: {
        tabs.currentIndex = page.pagerOnlyMode || pager.unreadCount > 0 ? 1 : 0
        pickTalkgroup()
        pager.refresh()
    }

    Connections {
        target: page.pager

        function onOptionsChanged() {
            page.pickTalkgroup()
        }

        function onOnlineUsersChanged() {
            onlineCombo.currentIndex = -1
        }

        function onSendFinished(success) {
            if (success) {
                page.resetBridgeForwarding()
                messageInput.text = ""
                page.clearReply()
            }
        }

        function onProfileChanged() {
            page.resetBridgeForwarding()
            page.clearReply()
            recipients.text = ""
            messageInput.text = ""
            replaceDraftConfirm.pendingMessage = null
            replaceDraftConfirm.close()
            recipientDetails.close()
        }
    }

    Timer {
        interval: 15000
        repeat: true
        running: page.visible && !Qt.inputMethod.visible

        onTriggered: {
            page.pager.refreshHistory()

            if (tabs.currentIndex === 0)
                page.pager.refreshOnline(page.selectedTg)
        }
    }

    Dialog {
        id: replaceDraftConfirm
        property var pendingMessage: null

        anchors.centerIn: Overlay.overlay
        width: Math.min(page.width - 30, 320)
        modal: true
        title: qsTr("Discard draft")
        standardButtons: Dialog.Ok | Dialog.Cancel

        contentItem: Label {
            text: qsTr("Discard the current draft and write a reply?")
            wrapMode: Text.WordWrap
        }

        onAccepted: {
            if (pendingMessage)
                page.prepareReply(pendingMessage)

            pendingMessage = null
        }

        onRejected: pendingMessage = null
    }

    Dialog {
        id: recipientDetails

        property int messageTg: 0
        property string messageText: ""

        anchors.centerIn: Overlay.overlay
        width: Math.min(page.width - 24, 440)
        height: Math.min(page.height * 0.8, 520)

        modal: true
        title: qsTr("Recipients · TG %1").arg(messageTg)
        standardButtons: Dialog.Close

        onClosed: page.pager.clearRecipientStatuses()

        contentItem: ColumnLayout {
            spacing: 8

            Label {
                Layout.fillWidth: true
                text: recipientDetails.messageText
                textFormat: Text.PlainText
                wrapMode: Text.Wrap
                maximumLineCount: 3
                elide: Text.ElideRight
            }

            Label {
                Layout.fillWidth: true
                visible: page.pager.recipientStatusBusy
                    && page.pager.recipientStatuses.length === 0
                text: qsTr("Loading recipients...")
            }

            Label {
                Layout.fillWidth: true
                visible: page.pager.recipientStatusError.length > 0
                text: page.pager.recipientStatusError
                textFormat: Text.PlainText
                wrapMode: Text.WordWrap
            }

            ScrollView {
                id: recipientScroll
                Layout.fillWidth: true
                Layout.fillHeight: true

                clip: true
                contentWidth: availableWidth
                ScrollBar.horizontal.policy: ScrollBar.AlwaysOff

                ColumnLayout {
                    width: recipientScroll.availableWidth
                    spacing: 6

                    Repeater {
                        model: page.pager.recipientStatuses

                        delegate: Frame {
                            id: recipientCard

                            required property var modelData

                            Layout.fillWidth: true

                            contentItem: ColumnLayout {
                                RowLayout {
                                    Layout.fillWidth: true

                                    Label {
                                        Layout.fillWidth: true
                                        text: recipientCard.modelData.callsign
                                        textFormat: Text.PlainText
                                        wrapMode: Text.WrapAnywhere
                                        font.bold: true
                                    }

                                    Label {
                                        Layout.maximumWidth: recipientCard.width * 0.48
                                        text: page.recipientStatusLabel(
                                            recipientCard.modelData.status)
                                        wrapMode: Text.WordWrap
                                        horizontalAlignment: Text.AlignRight
                                    }
                                }

                                Label {
                                    Layout.fillWidth: true
                                    text: page.recipientStatusTime(
                                        recipientCard.modelData)
                                    visible: text.length > 0
                                    font.pixelSize: 11
                                    opacity: 0.7
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    Dialog {
        id: alarmDialog
        anchors.centerIn: Overlay.overlay
        width: Math.min(page.width - 30, 340)
        modal: true
        title: qsTr("Pager alarms")
        standardButtons: Dialog.Close

        contentItem: ColumnLayout {
            spacing: 10

            Label {
                text: qsTr("Active alarms: %1").arg(page.alarmCount)
                color: page.alarmCount > 0 ? "#ffc857" : "#40deed"
                font.bold: true
            }

            Switch {
                text: qsTr("Sound")
                checked: page.alarmSound
                onToggled: page.alarmSoundRequested(checked)
            }

            Switch {
                text: qsTr("Vibration")
                checked: page.alarmVibration
                onToggled: page.alarmVibrationRequested(checked)
            }

            Switch {
                text: qsTr("Camera flash")
                checked: page.alarmFlash
                onToggled: page.alarmFlashRequested(checked)
            }

            Label {
                text: qsTr("Repeat alarm")
            }

            ComboBox {
                Layout.fillWidth: true
                readonly property var periods: [0, 30, 60, 120, 300]
                model: [qsTr("Off"), "30 s", "60 s", "2 min", "5 min"]
                currentIndex: Math.max(0,
                    periods.indexOf(page.alarmRepeatSeconds))

                onActivated: function(index) {
                    page.alarmRepeatRequested(periods[index])
                }
            }

            Button {
                Layout.fillWidth: true
                text: qsTr("Test alarm")
                enabled: page.alarmSound || page.alarmVibration
                    || page.alarmFlash

                onClicked: {
                    page.pager.raiseAlarm(
                        "", page.alarmSound, page.alarmVibration, false)

                    if (page.alarmFlash)
                        page.pager.flashAlarm()
                }
            }

            Button {
                Layout.fillWidth: true
                text: qsTr("Silence alarms")
                onClicked: page.silenceAlarmsRequested()
            }
        }
    }

    Dialog {
        id: cqConfirm

        anchors.centerIn: Overlay.overlay
        width: Math.min(page.width - 30, 320)
        modal: true
        title: qsTr("Send CQ")
        standardButtons: Dialog.Ok | Dialog.Cancel

        contentItem: Label {
            text: page.bridgeForwardSelected
                ? qsTr("Send CQ on TG %1 and to public room %2?")
                    .arg(page.selectedTg).arg(page.bridgeRoomNames)
                : qsTr("Send to all authorized Pager users on TG %1, including offline users?")
                    .arg(page.selectedTg)
            textFormat: Text.PlainText
            wrapMode: Text.WordWrap
        }

        onAccepted: page.performSend()
    }

    ColumnLayout {
        anchors.fill: parent

        anchors.topMargin: page.contentPadding + page.safeAreaTop
        anchors.leftMargin: page.contentPadding + page.safeAreaLeft
        anchors.rightMargin: page.contentPadding + page.safeAreaRight
        anchors.bottomMargin: page.contentPadding + page.safeAreaBottom

        spacing: 8

        RowLayout {
            Layout.fillWidth: true

            Button {
                text: qsTr("Back")
                onClicked: page.backRequested()
            }

            ColumnLayout {
                Layout.fillWidth: true
                spacing: 1

                Label {
                    Layout.fillWidth: true
                    text: "FRN STAGING"
                    color: "#40deed"
                    font.bold: true
                    font.pixelSize: 17
                    elide: Text.ElideRight
                }

                Label {
                    Layout.fillWidth: true
                    text: page.pager.profileCallsign
                    color: "#98b6c8"
                    font.pixelSize: 12
                    textFormat: Text.PlainText
                    elide: Text.ElideRight
                }
            }

            Button {
                text: page.alarmCount > 0
                    ? "🔔 " + page.alarmCount : "🔔"

                font.pixelSize: 18
                highlighted: page.alarmCount > 0

                SequentialAnimation on opacity {
                    running: page.visible && page.alarmCount > 0
                    loops: Animation.Infinite
                    alwaysRunToEnd: true
                    NumberAnimation { from: 1.0; to: 0.65; duration: 650 }
                    NumberAnimation { from: 0.65; to: 1.0; duration: 650 }
                }

                onClicked: alarmDialog.open()
            }
        }

        Frame {
            Layout.fillWidth: true
            padding: 10

            background: Rectangle {
                radius: 12
                color: "#102632"
                border.color: page.pagerOnlyMode
                    ? "#40deed" : "#274454"
            }

            contentItem: RowLayout {
                ColumnLayout {
                    Layout.fillWidth: true
                    spacing: 3

                    Label {
                        text: "PAGER ONLY"
                        color: "#40deed"
                        font.bold: true
                        font.letterSpacing: 1.5
                    }

                    Label {
                        Layout.fillWidth: true
                        text: page.pagerOnlyMode
                            ? qsTr("Voice muted · PTT locked")
                            : qsTr("Voice + Pager")
                        color: "#98b6c8"
                        wrapMode: Text.WordWrap
                        font.pixelSize: 12
                    }
                }

                Switch {
                    checked: page.pagerOnlyMode
                    onToggled: page.pagerOnlyModeRequested(checked)
                }
            }
        }

        TabBar {
            id: tabs
            Layout.fillWidth: true

            TabButton {
                text: qsTr("Send")
            }

            TabButton {
                text: page.pager.unreadCount > 0
                    ? qsTr("Inbox (%1)").arg(page.pager.unreadCount)
                    : qsTr("Inbox")
            }

            TabButton {
                text: qsTr("Outbox")
            }
        }

        RowLayout {
            Layout.fillWidth: true
            visible: tabs.currentIndex === 0

            Button {
                Layout.fillWidth: true
                text: page.pager.sendBusy
                    ? qsTr("Sending...")
                    : qsTr("Send message")

                highlighted: true

                enabled: !page.pager.sendBusy
                    && page.selectedTg > 0
                    && messageInput.text.trim().length > 0
                    && messageInput.text.length <= 240
                    && (page.sendMode === "cq"
                        || recipients.text.trim().length > 0)

                onClicked: {
                    if (page.sendMode === "cq")
                        cqConfirm.open()
                    else
                        page.performSend()
                }
            }

            Button {
                visible: Qt.inputMethod.visible
                text: qsTr("Hide keyboard")

                onClicked: {
                    page.forceActiveFocus()
                    Qt.inputMethod.hide()
                }
            }
        }

        Label {
            Layout.fillWidth: true
            text: page.pager.statusText
            textFormat: Text.PlainText
            wrapMode: Text.WordWrap
            font.pixelSize: 12
            opacity: 0.8
        }

        Label {
            Layout.fillWidth: true
            visible: tabs.currentIndex === 1
                && page.pager.pendingAcknowledgementCount > 0
            text: qsTr("Awaiting your confirmation: %1")
                .arg(page.pager.pendingAcknowledgementCount)
            font.bold: true
            wrapMode: Text.WordWrap
        }

        ScrollView {
            id: scroll

            Layout.fillWidth: true
            Layout.fillHeight: true

            clip: true
            contentWidth: availableWidth
            ScrollBar.horizontal.policy: ScrollBar.AlwaysOff

            ColumnLayout {
                width: scroll.availableWidth
                spacing: 10

                ColumnLayout {
                    Layout.fillWidth: true
                    visible: tabs.currentIndex === 0
                    enabled: !page.pager.sendBusy

                    Frame {
                        Layout.fillWidth: true
                        visible: page.replying

                        contentItem: RowLayout {
                            Label {
                                Layout.fillWidth: true
                                text: qsTr("Reply to %1 · TG %2")
                                    .arg(page.replySender)
                                    .arg(page.replyTg)
                                textFormat: Text.PlainText
                                wrapMode: Text.WordWrap
                            }

                            Button {
                                text: qsTr("Cancel")
                                onClicked: page.clearReply()
                            }
                        }
                    }

                    Label {
                        text: qsTr("Talkgroup")
                    }

                    ComboBox {
                        id: tgCombo
                        Layout.fillWidth: true
                        enabled: !page.replying
                        model: page.pager.sendTalkgroups

                        displayText: page.selectedTg > 0
                            ? "TG " + page.selectedTg
                            : qsTr("No permitted TG")

                        onActivated: {
                            page.preferredTg = page.selectedTg
                            page.pager.refreshOnline(page.selectedTg)
                        }
                    }

                    Label {
                        text: qsTr("Recipient type")
                    }

                    ComboBox {
                        id: modeCombo
                        Layout.fillWidth: true
                        enabled: !page.replying

                        model: [
                            qsTr("Individual"),
                            qsTr("Group"),
                            qsTr("CQ")
                        ]
                    }

                    Label {
                        visible: page.sendMode !== "cq" && !page.replying
                        text: qsTr("Active users")
                    }

                    ComboBox {
                        id: onlineCombo
                        Layout.fillWidth: true

                        visible: page.sendMode !== "cq" && !page.replying
                        model: page.pager.onlineUsers
                        currentIndex: -1

                        displayText: currentIndex < 0
                            ? qsTr("Select online user")
                            : currentText

                        onActivated: {
                            const call = currentText

                            if (page.sendMode === "group" &&
                                    recipients.text.trim().length > 0) {
                                recipients.text += ", " + call
                            } else {
                                recipients.text = call
                            }

                            currentIndex = -1
                        }
                    }

                    Label {
                        visible: page.sendMode !== "cq"
                        text: qsTr("Recipient callsign")
                    }

                    TextField {
                        id: recipients
                        Layout.fillWidth: true
                        visible: page.sendMode !== "cq"

                        readOnly: page.replying
                        maximumLength: 700

                        placeholderText: page.sendMode === "group"
                            ? "OB508A, OB236, OB777"
                            : "OB508A"

                        inputMethodHints:
                            Qt.ImhPreferUppercase | Qt.ImhNoPredictiveText
                    }

                    Label {
                        text: qsTr("Message")
                    }

                    TextArea {
                        id: messageInput
                        Layout.fillWidth: true
                        Layout.preferredHeight: 100

                        wrapMode: TextEdit.Wrap

                        placeholderText: qsTr("Enter Pager message")
                    }

                    Label {
                        Layout.fillWidth: true
                        horizontalAlignment: Text.AlignRight
                        text: messageInput.text.length + " / 240"
                        color: messageInput.text.length > 240
                            ? "#c62828" : palette.text
                    }

                    CheckBox {
                        id: deliveryCheck
                        Layout.fillWidth: true
                        checked: true
                        text: qsTr("Request delivery receipt")
                    }

                    CheckBox {
                        id: ackCheck
                        Layout.fillWidth: true
                        checked: true
                        text: qsTr("Require acknowledgement")
                    }

                    CheckBox {
                        id: bridgeForwardCheck
                        Layout.fillWidth: true
                        visible: page.bridgeForwardAvailable
                        enabled: !page.pager.sendBusy
                        checked: false
                        text: qsTr("Forward also to %1")
                            .arg(page.bridgeRoomNames)
                    }

                    Label {
                        Layout.fillWidth: true
                        visible: page.bridgeForwardAvailable
                        text: qsTr("The message will be visible to everyone in the public room.")
                        textFormat: Text.PlainText
                        wrapMode: Text.WordWrap
                        font.pixelSize: 12
                        color: "#ffc857"
                    }
                }

                Label {
                    Layout.fillWidth: true

                    visible: tabs.currentIndex === 1
                        ? page.pager.inbox.length === 0
                        : tabs.currentIndex === 2
                          && page.pager.outbox.length === 0

                    text: qsTr("No messages")
                    horizontalAlignment: Text.AlignHCenter
                    opacity: 0.7
                }

                Repeater {
                    model: tabs.currentIndex === 1
                        ? page.pager.inbox
                        : tabs.currentIndex === 2
                          ? page.pager.outbox : []

                    delegate: Frame {
                        id: messageCard

                        required property var modelData

                        Layout.fillWidth: true

                        readonly property bool incoming: tabs.currentIndex === 1
                        readonly property bool confirmed:
                            incoming && !!modelData.acknowledged_at
                        readonly property bool needsConfirmation:
                            incoming && !!modelData.require_ack && !confirmed

                        readonly property color accent:
                            confirmed ? "#63dfad"
                            : needsConfirmation ? "#ffc857"
                            : "#40deed"

                        padding: 14

                        background: Rectangle {
                            radius: 14
                            color: "#102632"
                            border.color: messageCard.needsConfirmation
                                ? "#987437" : "#274454"

                            Rectangle {
                                width: 3
                                height: Math.max(0, parent.height - 20)
                                anchors.left: parent.left
                                anchors.top: parent.top
                                anchors.topMargin: 10
                                radius: 2
                                color: messageCard.accent
                            }
                        }

                        contentItem: ColumnLayout {
                            spacing: 6

                            Label {
                                Layout.fillWidth: true

                                text: (tabs.currentIndex === 1
                                    ? messageCard.modelData.sender + " · "
                                    : "")
                                    + "TG " + messageCard.modelData.tg
                                    + " · "
                                    + String(messageCard.modelData.mode).toUpperCase()

                                textFormat: Text.PlainText
                                wrapMode: Text.WordWrap
                                font.bold: true
                                color: messageCard.accent
                                font.pixelSize: 15
                            }

                            Label {
                                Layout.fillWidth: true
                                text: String(messageCard.modelData.created_at)
                                    + " UTC"
                                font.pixelSize: 11
                                opacity: 0.7
                            }

                            Label {
                                Layout.fillWidth: true
                                font.pixelSize: 16
                                color: "#e1f4ff"
                                text: messageCard.modelData.message
                                textFormat: Text.PlainText
                                wrapMode: Text.Wrap
                            }

                            Label {
                                Layout.fillWidth: true
                                visible: !!messageCard.modelData.reply_to_message_id
                                text: qsTr("Reply to message")
                                opacity: 0.7
                            }

                            Label {
                                Layout.fillWidth: true
                                visible: tabs.currentIndex === 1
                                    && !!messageCard.modelData.require_ack
                                    && !messageCard.modelData.acknowledged_at
                                text: qsTr("Acknowledgement requested")
                                color: "#ffc857"
                                wrapMode: Text.WordWrap
                                font.bold: true
                            }

                            Button {
                                visible: tabs.currentIndex === 1

                                text: messageCard.modelData.acknowledged_at
                                    ? qsTr("Confirmed")
                                    : qsTr("Confirm")

                                highlighted: messageCard.needsConfirmation
                                enabled: !messageCard.modelData.acknowledged_at

                                onClicked: page.pager.acknowledge(
                                    String(messageCard.modelData.message_id)
                                )
                            }

                            RowLayout {
                                Layout.fillWidth: true
                                visible: tabs.currentIndex === 1
                                    && page.canReply(messageCard.modelData)
                                enabled: !page.pager.sendBusy

                                Button {
                                    Layout.fillWidth: true
                                    text: qsTr("Reply")
                                    onClicked: page.beginReply(
                                        messageCard.modelData)
                                }

                            }

                            ColumnLayout {
                                Layout.fillWidth: true
                                visible: tabs.currentIndex === 2
                                spacing: 4

                                Label {
                                    Layout.fillWidth: true
                                    wrapMode: Text.WordWrap
                                    text: qsTr("Waiting for connection: %1 · Awaiting delivery: %2")
                                        .arg(messageCard.modelData.queued_count || 0)
                                        .arg(Math.max(0,
                                            Number(messageCard.modelData.recipient_count || 0)
                                            - Number(messageCard.modelData.queued_count || 0)
                                            - Number(messageCard.modelData.delivered_count || 0)))
                                }

                                Label {
                                    Layout.fillWidth: true
                                    wrapMode: Text.WordWrap

                                    text: qsTr("Delivered %1/%2 · Confirmed %3/%2 · Replied %4")
                                        .arg(messageCard.modelData.delivered_count || 0)
                                        .arg(messageCard.modelData.recipient_count || 0)
                                        .arg(messageCard.modelData.acknowledged_count || 0)
                                        .arg(messageCard.modelData.replied_count || 0)
                                }

                                Button {
                                    Layout.fillWidth: true
                                    text: qsTr("Recipients")

                                    onClicked: {
                                        recipientDetails.messageTg =
                                            Number(messageCard.modelData.tg)
                                        recipientDetails.messageText =
                                            String(messageCard.modelData.message)

                                        page.pager.refreshRecipientStatuses(
                                            String(messageCard.modelData.message_id)
                                        )

                                        recipientDetails.open()
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}
