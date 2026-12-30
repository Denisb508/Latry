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

    readonly property int selectedTg:
        tgCombo.currentIndex >= 0
        && tgCombo.currentIndex < pager.sendTalkgroups.length
        ? Number(pager.sendTalkgroups[tgCombo.currentIndex]) : 0

    readonly property string sendMode:
        modeCombo.currentIndex === 2 ? "cq"
        : modeCombo.currentIndex === 1 ? "group" : "individual"

    signal backRequested()

    function pickTalkgroup() {
        const tgs = page.pager.sendTalkgroups || []

        let index = tgs.indexOf(page.preferredTg)

        if (index < 0)
            index = tgs.indexOf(page.pager.activeTalkgroup)

        if (index < 0)
            index = tgs.indexOf(32799)

        tgCombo.currentIndex = index >= 0 ? index : (tgs.length ? 0 : -1)

        page.pager.refreshOnline(page.selectedTg)
    }

    function performSend() {
        page.forceActiveFocus()
        Qt.inputMethod.hide()

        page.pager.sendMessage(
            page.selectedTg,
            page.sendMode,
            recipients.text,
            messageInput.text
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
            if (success)
                messageInput.text = ""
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
        id: cqConfirm

        anchors.centerIn: Overlay.overlay
        width: Math.min(page.width - 30, 320)
        modal: true
        title: qsTr("Send CQ")
        standardButtons: Dialog.Ok | Dialog.Cancel

        contentItem: Label {
            text: qsTr("Send to all active Pager users on TG %1?")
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

                    Label {
                        text: qsTr("Talkgroup")
                    }

                    ComboBox {
                        id: tgCombo
                        Layout.fillWidth: true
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

                        model: [
                            qsTr("Individual"),
                            qsTr("Group"),
                            qsTr("CQ")
                        ]
                    }

                    Label {
                        visible: page.sendMode !== "cq"
                        text: qsTr("Active users")
                    }

                    ComboBox {
                        id: onlineCombo
                        Layout.fillWidth: true

                        visible: page.sendMode !== "cq"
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

                            Label {
                                Layout.fillWidth: true
                                visible: tabs.currentIndex === 2
                                wrapMode: Text.WordWrap

                                text: qsTr("Delivered %1/%2 · Confirmed %3/%2")
                                    .arg(messageCard.modelData.delivered_count || 0)
                                    .arg(messageCard.modelData.recipient_count || 0)
                                    .arg(messageCard.modelData.acknowledged_count || 0)
                            }
                        }
                    }
                }
            }
        }
    }
}
