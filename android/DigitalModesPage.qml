pragma ComponentBehavior: Bound

import QtQuick
import QtQuick.Controls
import QtQuick.Layouts
import QtQuick.Dialogs as NativeDialogs

Page {
    id: page

    required property var reflectorClient
    required property string profileCallsign
    required property real contentPadding
    required property real safeAreaTop
    required property real safeAreaLeft
    required property real safeAreaRight
    required property real safeAreaBottom
    required property color surfaceColor
    required property color borderColor

    property url selectedImage: ""
    property string resultText: ""

    signal backRequested()

    readonly property bool transmitting:
        reflectorClient.digitalTxActive

    readonly property bool canSend:
        reflectorClient.connectionStatus.startsWith("Connected")
        && reflectorClient.audioReady
        && reflectorClient.selectedTalkgroup > 0
        && !reflectorClient.pttActive
        && !reflectorClient.isReceivingAudio
        && reflectorClient.currentTalker === ""

    function utf8Size(value) {
        try {
            return unescape(encodeURIComponent(value)).length
        } catch (e) {
            return 999999
        }
    }

    Component.onCompleted: {
        const match = profileCallsign.trim().toUpperCase()
            .match(/^([A-Z0-9]{1,6})(?:-([0-9]{1,2}))?$/)

        if (match && Number(match[2] || 0) <= 15) {
            sourceCall.text = match[1]
            sourceSsid.value = Number(match[2] || 0)
        }
    }

    StackView.onRemoved: {
        if (page.transmitting)
            page.reflectorClient.forcePttRelease()
    }

    Connections {
        target: page.reflectorClient

        function onDigitalTxCompleted(success) {
            page.resultText = success
                ? qsTr("Transmission complete")
                : qsTr("Transmission interrupted")
        }
    }

    NativeDialogs.FileDialog {
        id: imagePicker
        title: qsTr("Select SSTV image")
        fileMode: NativeDialogs.FileDialog.OpenFile
        nameFilters: [qsTr("Images (*.png *.jpg *.jpeg *.webp)")]

        onAccepted: {
            page.selectedImage = selectedFile
            page.resultText = ""
        }
    }

    ColumnLayout {
        anchors.fill: parent
        anchors.topMargin: page.contentPadding + page.safeAreaTop
        anchors.leftMargin: page.contentPadding + page.safeAreaLeft
        anchors.rightMargin: page.contentPadding + page.safeAreaRight
        anchors.bottomMargin: page.contentPadding + page.safeAreaBottom
        spacing: 10

        RowLayout {
            Layout.fillWidth: true

            Button {
                text: qsTr("Back")
                enabled: !page.transmitting
                onClicked: page.backRequested()
            }

            Label {
                Layout.fillWidth: true
                text: qsTr("Digital Modes")
                font.bold: true
                font.pixelSize: 18
            }

            Label {
                text: "TG " + page.reflectorClient.selectedTalkgroup
            }
        }

        TabBar {
            id: tabs
            Layout.fillWidth: true
            enabled: !page.transmitting

            TabButton {
                text: qsTr("Packet Radio")
            }

            TabButton {
                text: qsTr("SSTV")
            }

            TabButton {
                text: qsTr("RX")
            }
        }

        RowLayout {
            Layout.fillWidth: true
            visible: tabs.currentIndex === 0

                Button {
                    Layout.fillWidth: true
                    text: qsTr("Send packet")
                    highlighted: true

                    enabled: page.canSend
                        && sourceCall.acceptableInput
                        && destinationCall.acceptableInput
                        && message.text.length > 0
                        && page.utf8Size(message.text) <= 256

                    onClicked: {
                        page.forceActiveFocus()
                        Qt.inputMethod.hide()
                        const ok = page.reflectorClient.sendAx25Packet(
                            sourceCall.text, sourceSsid.value,
                            destinationCall.text, destinationSsid.value,
                            message.text)

                        page.resultText = ok
                            ? qsTr("Sending packet...")
                            : qsTr("Packet transmission rejected")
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

                Frame {
                    Layout.fillWidth: true
                    visible: tabs.currentIndex === 0

                    background: Rectangle {
                        radius: 10
                        color: page.surfaceColor
                        border.color: page.borderColor
                    }

                    contentItem: ColumnLayout {
                        spacing: 8

                        Label {
                            text: "AX.25 / Bell 202 / 1200 Bd"
                            font.bold: true
                        }

                        Label { text: qsTr("Source callsign / SSID") }

                        RowLayout {
                            Layout.fillWidth: true

                            TextField {
                                id: sourceCall
                                Layout.fillWidth: true
                                maximumLength: 6
                                placeholderText: qsTr("Callsign")
                                inputMethodHints: Qt.ImhPreferUppercase
                                validator: RegularExpressionValidator {
                                    regularExpression: /^[A-Za-z0-9]{1,6}$/
                                }
                            }

                            SpinBox {
                                id: sourceSsid
                                from: 0
                                to: 15
                            }
                        }

                        Label { text: qsTr("Destination / SSID") }

                        RowLayout {
                            Layout.fillWidth: true

                            TextField {
                                id: destinationCall
                                Layout.fillWidth: true
                                maximumLength: 6
                                text: "CQ"
                                validator: RegularExpressionValidator {
                                    regularExpression: /^[A-Za-z0-9]{1,6}$/
                                }
                            }

                            SpinBox {
                                id: destinationSsid
                                from: 0
                                to: 15
                            }
                        }

                        TextArea {
                            id: message
                            Layout.fillWidth: true
                            Layout.preferredHeight: 64
                            Layout.minimumHeight: 64
                            Layout.maximumHeight: 64
                            placeholderText: qsTr("Enter packet message")
                            wrapMode: TextEdit.Wrap
                            enabled: !page.transmitting
                        }

                        Label {
                            text: page.utf8Size(message.text) + " / 256 bytes"
                        }

                    }
                }

                Frame {
                    Layout.fillWidth: true
                    visible: tabs.currentIndex === 1

                    background: Rectangle {
                        radius: 10
                        color: page.surfaceColor
                        border.color: page.borderColor
                    }

                    contentItem: ColumnLayout {
                        spacing: 8

                        Label {
                            text: "Robot 36 / 320 × 240 / 37 s"
                            font.bold: true
                        }

                        Rectangle {
                            Layout.fillWidth: true
                            Layout.preferredHeight: 210
                            color: "black"
                            radius: 6
                            clip: true

                            Image {
                                id: preview
                                anchors.fill: parent
                                source: page.selectedImage
                                fillMode: Image.PreserveAspectFit
                                asynchronous: true
                                cache: false
                            }

                            Label {
                                anchors.centerIn: parent
                                visible: page.selectedImage.toString() === ""
                                    || preview.status === Image.Error
                                text: qsTr("Select an image")
                                color: "white"
                            }
                        }

                        Button {
                            Layout.fillWidth: true
                            text: qsTr("Choose image")
                            enabled: !page.transmitting
                            onClicked: imagePicker.open()
                        }

                        Button {
                            Layout.fillWidth: true
                            text: qsTr("Send SSTV")
                            highlighted: true
                            enabled: page.canSend
                                && page.selectedImage.toString() !== ""

                            onClicked: {
                                const ok = page.reflectorClient.sendRobot36Image(
                                    page.selectedImage)

                                page.resultText = ok
                                    ? qsTr("Sending image...")
                                    : qsTr("Unable to transmit image")
                            }
                        }
                    }
                }

                Frame {
                    Layout.fillWidth: true
                    visible: tabs.currentIndex === 2

                    contentItem: ColumnLayout {
                        spacing: 8

                        Label {
                            text: qsTr("Received SSTV - Robot 36")
                            font.bold: true
                        }

                        Rectangle {
                            Layout.fillWidth: true
                            Layout.preferredHeight: 220
                            color: "black"
                            radius: 6

                            Image {
                                anchors.fill: parent
                                source: page.reflectorClient.receivedRobot36Image
                                fillMode: Image.PreserveAspectFit
                                cache: false
                                asynchronous: true
                            }

                            Label {
                                anchors.centerIn: parent
                                visible: page.reflectorClient.receivedRobot36Image.toString() === ""
                                text: qsTr("Waiting for image")
                                color: "white"
                            }
                        }

                        Label {
                            Layout.fillWidth: true
                            wrapMode: Text.WordWrap
                            text: page.reflectorClient.receivedRobot36Info
                        }

                        Label {
                            text: qsTr("Received AX.25 packets")
                            font.bold: true
                        }

                        Label {
                            visible: page.reflectorClient.receivedAx25Packets.length === 0
                            text: qsTr("Waiting for packets")
                        }

                        Repeater {
                            model: page.reflectorClient.receivedAx25Packets

                            delegate: Frame {
                                id: packetFrame
                                required property var modelData
                                Layout.fillWidth: true

                                contentItem: ColumnLayout {
                                    Label {
                                        Layout.fillWidth: true
                                        text: packetFrame.modelData.source
                                            + " > "
                                            + packetFrame.modelData.destination
                                        font.bold: true
                                        textFormat: Text.PlainText
                                    }

                                    Label {
                                        Layout.fillWidth: true
                                        text: packetFrame.modelData.time
                                            + " | Selected TG "
                                            + packetFrame.modelData.selectedTg
                                    }

                                    Label {
                                        Layout.fillWidth: true
                                        wrapMode: Text.WrapAnywhere
                                        textFormat: Text.PlainText
                                        text: packetFrame.modelData.message
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        Label {
            Layout.fillWidth: true
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap

            text: page.transmitting
                ? qsTr("TX") + " " + page.reflectorClient.txTimeString
                : page.resultText !== "" ? page.resultText
                : page.canSend ? qsTr("Ready")
                : qsTr("Connect and select a free talkgroup")
        }

        Button {
            Layout.fillWidth: true
            visible: page.transmitting
            text: qsTr("STOP TX")
            highlighted: true
            onClicked: page.reflectorClient.forcePttRelease()
        }
    }
}
