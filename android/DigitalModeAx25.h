#pragma once

#include <cstdint>
#include <string>
#include <string_view>
#include <vector>

namespace LatryDigital {

struct Ax25Address {
    std::string callsign;
    uint8_t ssid = 0;
};

std::vector<float> encodeAx25Afsk1200(
    const Ax25Address& source,
    const Ax25Address& destination,
    std::string_view information);

}
