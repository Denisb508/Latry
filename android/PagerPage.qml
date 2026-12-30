pragma ComponentBehavior: Bound

import QtQuick
import QtQuick.Controls
import QtQuick.Layouts

Page {
    id: page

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
        case "queued": return qsTr("Waiting for TG")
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

        page.pager.sendMessageWithOptions(
            page.selectedTg,
            page.sendMode,
            page.replying ? page.replySender : recipients.text,
            messageInput.text,
            deliveryCheck.checked,
            ackCheck.checked,
            page.replyToMessageId
        )
    }

    Component.onCompleted: {
        tabs.currentIndex = pager.unreadCount > 0 ? 1 : 0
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
                messageInput.text = ""
                page.clearReply()
            }
        }

        function onProfileChanged() {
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
        id: cqConfirm

        anchors.centerIn: Overlay.overlay
        width: Math.min(page.width - 30, 320)
        modal: true
        title: qsTr("Send CQ")
        standardButtons: Dialog.Ok | Dialog.Cancel

        contentItem: Label {
            text: qsTr("Send to all authorized Pager users on TG %1, including offline users?")
                .arg(page.selectedTg)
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

            Label {
                Layout.fillWidth: true
                text: qsTr("Latry Pager")
                font.bold: true
                font.pixelSize: 18
            }

            Label {
                text: page.pager.profileCallsign
                textFormat: Text.PlainText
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
                                wrapMode: Text.WordWrap
                                font.bold: true
                            }

                            Button {
                                visible: tabs.currentIndex === 1

                                text: messageCard.modelData.acknowledged_at
                                    ? qsTr("Confirmed")
                                    : qsTr("Confirm")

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
                                    text: qsTr("Waiting for TG: %1 · Awaiting delivery: %2")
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
