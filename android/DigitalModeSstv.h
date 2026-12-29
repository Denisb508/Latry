#pragma once

#include <cstdint>
#include <vector>

namespace LatryDigital {

constexpr int Robot36Width = 320;
constexpr int Robot36Height = 240;

std::vector<float> encodeRobot36(
    const std::vector<uint8_t>& rgb);

}
